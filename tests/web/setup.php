<?php

/**
 * Creates a tenant, key, and field policy for tests/web/fpm.sh and tests/servers/run.sh. Prints the
 * environment of the requests: as PHP-FPM pool settings, or with the argument `shell` as exports.
 */

declare(strict_types=1);

require getenv('PQCA_AUTOLOAD') ?: __DIR__ . '/../../vendor/autoload.php';

use PqcAgility\Provisioning;

$web = new class () {
    use PqcAgility\Tests\Support;

    public function setUp(): void
    {
        self::roleEnv('PQCA_PHP_POL', 'pqca_pol', 'pol-test-only');
        self::roleEnv('PQCA_PHP_PROV', 'pqca_prov', 'prov-test-only');
        self::roleEnv('PQCA_WEB_RT', 'pqca_rt', 'rt-test-only');
        [$org, $service] = [self::uuid7(), 'web-' . substr(self::uuid7(), 24)];
        (new Provisioning(self::config('PQCA_PHP_POL')))->assignProfile('NIST_FIPS', '2026-01-01', self::actor(), $org);
        $prov = new Provisioning(self::config('PQCA_PHP_PROV'));
        $prov->addKeyVersion('web-contact', self::actor(), $org, blindIndexAlgorithm: 'HMAC-SHA512');
        $prov->upsertFieldPolicy(self::actor(), [
            'service_name' => $service, 'table_name' => 'customers', 'column_name' => 'email',
            'classification' => 'sensitive_searchable', 'key_label' => 'web-contact',
            'blind_index_mode' => 'standalone', 'normalization_rule' => 'nfc_trim_lower',
        ]);
        putenv("PQCA_WEB_ORG={$org}");
        putenv('PQCA_WEB_CONFIG=' . base64_encode(json_encode(self::config('PQCA_WEB_RT', service_name: $service))));
        foreach (getenv() as $name => $value) {
            if (str_starts_with($name, 'PQCA_WEB_')) {
                echo in_array('shell', $_SERVER['argv'], true)
                    ? 'export ' . $name . '=' . escapeshellarg($value) . "\n"
                    : "env[{$name}] = \"{$value}\"\n";
            }
        }
    }
};
$web->setUp();
