<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Engine;
use PqcAgility\Erasure;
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

    /** Signed checkpoints: written by the policy administration role, refused to the provisioning role. */
    private function checkCheckpoints(Provisioning $prov): void
    {
        $key = $prov->generateCheckpointKey();
        self::assertStringStartsWith('sha256:', $key['signer_key_id']);
        $path = tempnam(sys_get_temp_dir(), 'pqca-cp');
        file_put_contents($path, $key['key_file']);
        try {
            $signed = [
                'signer' => ['kind' => 'key_file', 'path' => $path],
                'trusted_keys' => [$key['signer_key_id'] => $key['public_key_b64']],
            ];
            $admin = new Provisioning(self::config('PQCA_PHP_POL', audit_checkpoints: $signed));
            $cp = $admin->writeCheckpoint();
            self::assertSame($key['signer_key_id'], $cp['signer_key_id']);
            self::assertContains($cp, $admin->checkpoints());
            self::assertGreaterThanOrEqual(2, $admin->verifyAuditChainWith([$cp]));
            $forged = ['event_count' => (string) ((int) $cp['event_count'] + 1)] + $cp;
            $this->expectThrowsPqca(fn () => $admin->verifyAuditChainWith([$forged]));
            $writer = new Provisioning(self::config('PQCA_PHP_PROV', audit_checkpoints: $signed));
            $this->expectThrowsPqca(fn () => $writer->writeCheckpoint());
            // The same signer serves the erasure event chain, under the erasure operator's role.
            self::roleEnv('PQCA_PHP_ERA', 'pqca_erase', 'erase-test-only');
            $erasure = new Erasure(self::config('PQCA_PHP_ERA', audit_checkpoints: $signed));
            $report = $erasure->verifyEventChain();
            $ecp = $erasure->writeErasureCheckpoint();
            self::assertSame('data_subject_erasure_events', $ecp['chain_name']);
            self::assertSame((string) $report['events'], $ecp['event_count']);
            self::assertContains($ecp, $erasure->erasureCheckpoints());
            // Stored checkpoints too: those of other runs in a shared database are under keys not
            // trusted here, and are refused.
            $stored = $erasure->erasureCheckpoints();
            $ours = array_filter($stored, fn (array $c): bool => $c['signer_key_id'] === $key['signer_key_id']);
            if (count($ours) === count($stored)) {
                self::assertSame(
                    $report + ['checkpoints_checked' => 1 + count($stored)],
                    $erasure->verifyEventChainWithCheckpoints([$ecp], includeStored: true, previous: $report),
                );
            } else {
                $this->expectThrowsPqca(fn () => $erasure->verifyEventChainWithCheckpoints([$ecp], includeStored: true));
            }
            self::assertSame(
                $report + ['checkpoints_checked' => 1],
                $erasure->verifyEventChainWithCheckpoints([$ecp], previous: $report),
            );
            $past = ['event_count' => (string) ($report['events'] + 1)] + $ecp;
            $this->expectThrowsPqca(fn () => $erasure->verifyEventChainWithCheckpoints([$past]));
            $this->expectThrowsPqca(fn () => $erasure->verifyEventChainWithCheckpoints($ecp));
            $this->expectThrowsPqca(fn () => $erasure->verifyEventChainWithCheckpoints([$ecp], previous: []));
        } finally {
            unlink($path);
        }
    }

    private function expectThrowsPqca(callable $f): void
    {
        try {
            $f();
        } catch (PqcaException) {
            return;
        }
        self::fail('expected a PqcaException');
    }

    public function testErasureEventChain(): void
    {
        self::roleEnv('PQCA_PHP_ERA', 'pqca_erase', 'erase-test-only');
        $erasure = new Erasure(self::config('PQCA_PHP_ERA'));
        $since = (int) (microtime(true) * 1000);
        $subject = self::uuid7();
        $erasure->setRetention($subject, 'php-chain', self::actor(), until: '2030-01-01');
        // Two holds on one subject: each has its own record; releasing one leaves the other.
        $h1 = $erasure->setLegalHold($subject, 'Litigation hold LH-1', self::actor());
        $h2 = $erasure->setLegalHold($subject, 'Regulator hold RH-1', self::actor());
        $this->assertNotSame($h1['legal_hold_id'], $h2['legal_hold_id']);
        $this->assertSame(
            ['holds_released' => 1, 'keys' => 0],
            $erasure->releaseLegalHold($subject, $h1['legal_hold_id'], self::actor()),
        );
        // A missing hold id or label is refused, never read as "all".
        $this->assertReason('invalid_request', fn () => $erasure->releaseLegalHold($subject, '', self::actor()));
        $this->assertReason(
            'invalid_request',
            fn () => $erasure->requestErasure($subject, '', 'php-none', '2026-12-30', self::actor()),
        );
        // An "all" method with an extra argument (a hold id or label meant to narrow it) is refused.
        $this->assertReason('invalid_request', fn () => $erasure->releaseAllLegalHolds($subject, self::actor(), null, 'x'));
        $this->assertReason(
            'invalid_request',
            fn () => $erasure->requestErasureAllLabels($subject, 'php-none', '2026-12-30', self::actor(), null, 'x'),
        );
        $this->assertSame(1, $erasure->releaseAllLegalHolds($subject, self::actor())['holds_released']);
        $report = $erasure->verifyEventChain();
        $this->assertGreaterThanOrEqual(5, $report['events']);
        $this->assertSame(0, $report['unchained_before_upgrade']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $report['last_row_hash']);
        $this->assertNotNull($report['last_erasure_event_id']);
        // A report kept from an earlier verification is checked against the chain.
        $this->assertSame($report, $erasure->verifyEventChainWith($report));
        // A missing earlier report is refused, never read as "no earlier report".
        $this->assertReason('invalid_request', fn () => $erasure->verifyEventChainWith([]));
        $this->assertReason('invalid_request', fn () => $erasure->verifyEventChain($report));
        try {
            $erasure->verifyEventChainWith(['events' => $report['events'] + 1] + $report);
            self::fail('expected a chain with fewer events than the saved report to fail');
        } catch (PqcaException $e) {
            $this->assertNotSame('', $e->reason);
        }
        // Replay checks the chain first; the counts cover the whole database.
        $replay = $erasure->replayErasureEvents($since, self::actor());
        $this->assertSame(['keys_deleted', 'hold_changes'], array_keys($replay));
        // A time in seconds, or in the future, is refused.
        foreach ([intdiv($since, 1000), $since + 3_600_000] as $bad) {
            try {
                $erasure->replayErasureEvents($bad, self::actor());
                self::fail('expected invalid_request');
            } catch (PqcaException $e) {
                $this->assertSame('invalid_request', $e->reason);
            }
        }
        // A retention rule of one label needs the label; the subject-wide rule has its own method.
        $this->assertReason('invalid_request', fn () => $erasure->releaseRetention($subject, '', 'php-chain', self::actor()));
        $this->assertSame(0, $erasure->releaseRetention($subject, 'php-none', 'php-chain', self::actor()));
        $this->assertReason(
            'invalid_request',
            fn () => $erasure->releaseSubjectRetention($subject, 'php-chain', self::actor(), null, 'php-none'),
        );
        $this->assertSame(1, $erasure->releaseSubjectRetention($subject, 'php-chain', self::actor()));
    }

    public function testListAndMoveTransitionActions(): void
    {
        $org = self::uuid7();
        $admin = new Provisioning(self::config('PQCA_PHP_POL'));
        // A new key version is checked against the tenant's profile, so the tenant needs one.
        $admin->assignProfile('NIST_FIPS', '2026-01-01', self::actor(), $org);
        $prov = new Provisioning(self::config('PQCA_PHP_PROV'));
        $prov->addKeyVersion('php-pre-hybrid', self::actor(), $org);
        // The tenant then follows a profile that asks for hybrids: version 1 draws findings.
        $admin->assignProfile('EU_BSI_HYBRID', '2026-12-01', self::actor(), $org);
        $report = $admin->evaluatePolicy('2026-12-25', self::actor());
        self::assertSame(0, $report['closed']);
        $mine = $admin->listActions(orgId: $org, keyLabel: 'php-pre-hybrid');
        self::assertNotEmpty($mine);
        foreach ($mine as $a) {
            self::assertSame(['proposed', 1], [$a['state'], $a['key_version']]);
        }
        self::assertSame(array_slice($mine, 0, 1), $admin->listActions(orgId: $org, keyLabel: 'php-pre-hybrid', limit: 1));
        $id = $mine[0]['action_id'];
        $admin->setActionState($id, 'approved', 'rotate to a hybrid', self::actor());
        $approved = $admin->listActions(['approved'], $org, 'php-pre-hybrid');
        self::assertSame([$id], array_column($approved, 'action_id'));
        self::assertSame('rotate to a hybrid', $approved[0]['state_reason']);
        $this->assertReason('transition_not_allowed', fn () => $admin->setActionState($id, 'proposed', 'undo', self::actor()));
        $this->assertReason('invalid_request', fn () => $admin->listActions(limit: 0));
        // Reading needs no more than the provisioning credential; changing is refused.
        self::assertCount(count($mine), $prov->listActions(['proposed', 'approved'], $org, 'php-pre-hybrid'));
        $this->assertReason('store_refused', fn () => $prov->setActionState($id, 'done', 'rotated', self::actor()));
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
        $this->checkCheckpoints($prov);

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
        // The format count is for per-person (Mode C) columns only.
        $this->assertReason('policy_not_supported', fn () => $engine->countSubjectValues(
            ['kind' => 'sidecar', 'table' => 'crypto_envelopes'],
            'customers',
            'email',
            $org,
        ));
        // Failures are counted for monitoring.
        $counts = $engine->securityCounts();
        self::assertSame(3, $counts['failures']);
        self::assertSame(['count_subject_values' => 1, 'open_field' => 2], $counts['by_operation']);
        self::assertSame(1, $counts['by_reason']['policy_not_supported']);
        // Cached keys dropped at once (one label, then all) reload on the next use.
        $engine->invalidateKeys('php-contact', $org);
        $engine->invalidateKeys();
        self::assertSame('Alice@Example.com', $engine->openField('customers', 'email', [$row], $stored));
        $this->assertReason('invalid_request', fn () => $engine->invalidateKeys(null, $org));

        // Files by key label: the engine resolves the keys and makes the file_id.
        $stream = static function (string $bytes) {
            $s = fopen('php://temp', 'w+b');
            fwrite($s, $bytes);
            rewind($s);
            return $s;
        };
        $document = random_bytes(3 * 4096 + 7);
        $sealed = $stream('');
        $info = $engine->protectFile($stream($document), $sealed, 'php-contact', $org, 4096);
        self::assertSame([4, strlen($document)], [(int) $info['chunk_count'], (int) $info['plaintext_length']]);
        $object = stream_get_contents($sealed, -1, 0);
        self::assertSame(strlen($object), (int) $info['object_length']);
        foreach (['whole_file', 'progressive'] as $mode) {
            $out = $stream('');
            self::assertSame(strlen($document), $engine->openFile($stream($object), $out, 'php-contact', $mode, $info['file_id']));
            self::assertSame($document, stream_get_contents($out, -1, 0));
        }
        $out = $stream('');
        self::assertSame(20, $engine->openFileRange($stream($object), 4090, 20, $out, 'php-contact', $info['file_id']));
        self::assertSame(substr($document, 4090, 20), stream_get_contents($out, -1, 0));
        $this->assertReason('binding_mismatch', fn () => $engine->openFile($stream($object), $stream(''), 'php-other'));
        $this->assertReason('context_mismatch', fn () => $engine->openFile($stream($object), $stream(''), 'php-contact', 'whole_file', self::uuid7()));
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
