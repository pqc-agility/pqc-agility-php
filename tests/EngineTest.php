<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Engine;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

/** End to end against PostgreSQL, each handle under its own database role. */
final class EngineTest extends TestCase
{
    use Support;

    protected function setUp(): void
    {
        self::requireDatabase();
        self::roleEnv('PQCA_PHP_POL', 'pqca_pol', 'pol-test-only');
        self::roleEnv('PQCA_PHP_PROV', 'pqca_prov', 'prov-test-only');
        self::roleEnv('PQCA_PHP_RT', 'pqca_rt', 'rt-test-only');
    }

    public function testProvisionProtectSearchOpen(): void
    {
        [$org, $service] = [self::uuid7(), 'php-' . substr(self::uuid7(), 24)];
        $admin = new Provisioning(self::config('PQCA_PHP_POL'));
        $admin->assignProfile('NIST_FIPS', '2026-01-01', self::actor(), $org);

        $prov = new Provisioning(self::config('PQCA_PHP_PROV'));
        $b = $prov->addKeyVersion('php-contact', self::actor(), $org, blindIndexAlgorithm: 'HMAC-SHA512');
        self::assertSame([$org, 'php-contact', 1], [$b['org_id'], $b['key_label'], $b['key_version']]);
        $this->assertReason('policy_refused', fn () => $prov->addKeyVersion(
            'php-weak',
            self::actor(),
            $org,
            dsAlgorithm: 'SLH-DSA-SHA2-128s',
        ));
        $prov->upsertFieldPolicy(self::actor(), [
            'service_name' => $service, 'table_name' => 'customers', 'column_name' => 'email',
            'classification' => 'sensitive_searchable', 'key_label' => 'php-contact',
            'blind_index_mode' => 'standalone', 'normalization_rule' => 'nfc_trim_lower',
        ]);
        self::assertGreaterThanOrEqual(2, $prov->verifyAuditChain());

        $bom = $prov->exportCbom();
        self::assertSame(['CycloneDX', '1.6'], [$bom['bomFormat'], $bom['specVersion']]);
        self::assertContains('php-contact v1 (encryption)', array_column($bom['components'], 'name'));
        self::assertStringNotContainsString($org, json_encode($bom));
        self::assertStringContainsString($org, json_encode($prov->exportCbom(includeTenants: true)));

        $engine = new Engine(self::config('PQCA_PHP_RT', service_name: $service));
        $row = self::uuid7();
        $stored = $engine->protectField('customers', 'email', [$row], 'Alice@Example.com', $org);
        self::assertSame('php-contact', $stored['key_label']);
        self::assertContains(
            $stored['blind_index'],
            $engine->blindIndexQuery('customers', 'email', '  ALICE@example.COM ', $org),
        );
        self::assertSame('Alice@Example.com', $engine->openField('customers', 'email', [$row], $stored));

        $end = str_ends_with($stored['signature'], 'AA') ? 'BB' : 'AA';
        $tampered = ['signature' => substr($stored['signature'], 0, -2) . $end] + $stored;
        foreach ([[self::uuid7(), $stored], [$row, $tampered]] as [$pk, $value]) {
            try {
                $engine->openField('customers', 'email', [$pk], $value);
            } catch (PqcaException $e) {
                self::assertStringNotContainsString('Alice', $e->getMessage());
                continue;
            }
            self::fail('a moved or changed value was opened');
        }
        $engine->close();
        $this->assertReason('closed', fn () => $engine->protectField('customers', 'email', ['x'], 'x'));
    }

    public function testAForkedProcessCannotUseTheParentsHandle(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix are not available');
        }
        $prov = new Provisioning(self::config('PQCA_PHP_PROV'));
        $pid = pcntl_fork();
        if ($pid === 0) {
            $refused = false;
            try {
                $prov->verifyAuditChain();
            } catch (PqcaException $e) {
                $refused = $e->reason === 'forked';
            }
            // Runs the handle's destructor, then leaves without PHPUnit's shutdown.
            unset($prov);
            posix_kill(posix_getpid(), $refused ? SIGKILL : SIGTERM);
        }
        pcntl_waitpid($pid, $status);
        self::assertSame(SIGKILL, pcntl_wtermsig($status));
        // The parent's connection still works.
        self::assertGreaterThanOrEqual(0, $prov->verifyAuditChain());
    }
}
