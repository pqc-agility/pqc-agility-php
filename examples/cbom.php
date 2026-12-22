<?php

/**
 * The live CBOM: which algorithms protect which data, exported as CycloneDX 1.6.
 *
 * A cryptography bill of materials (CBOM) lists the cryptographic assets in use. Source-code
 * scanners find the algorithms a program could call; the live CBOM is exported from the key metadata
 * itself, so it lists what is actually configured: each key version, its algorithms, and its status.
 * Feed it to an inventory tool, or compare exports over time during a migration.
 *
 * By default the export groups keys by purpose and leaves out tenant identifiers; pass
 * `includeTenants: true` to list them.
 *
 * Run: `examples/run.sh cbom` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Provisioning;

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
$org = newId();
$actor = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-1006');

// ---- Two purposes: a shared key for search and a public-key envelope for intake.
(new Provisioning(withDatabase($config, 'PQCA_POL')))->assignProfile('NIST_FIPS', '2026-01-01', $actor, orgId: $org);
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
$provisioning->addKeyVersion('inventory-pii', $actor, orgId: $org,
    dsAlgorithm: 'HMAC-SHA512', blindIndexAlgorithm: 'HMAC-SHA512');
$provisioning->addKeyVersion('inventory-intake', $actor, orgId: $org,
    kemAlgorithm: 'X25519MLKEM768', dsAlgorithm: 'ML-DSA-65', blindIndexAlgorithm: 'HMAC-SHA512');

// ---- Export: CycloneDX 1.6.
$cbom = $provisioning->exportCbom();
$text = json_encode($cbom, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
printf("%s %s, %d bytes\n", $cbom['bomFormat'], $cbom['specVersion'], strlen($text));
// The algorithms in the export (this database may hold keys from other examples too).
$algorithms = [];
foreach ($cbom['components'] ?? [] as $component) {
    if (($component['cryptoProperties']['assetType'] ?? null) === 'algorithm') {
        $algorithms[$component['name']] = true;
    }
}
ksort($algorithms);
echo 'algorithms: ', implode(', ', array_keys($algorithms)), "\n";
file_put_contents(sys_get_temp_dir() . '/live-cbom.json', $text);

/** The configuration file: `PQCA_CONFIG`, or the development example next to this file. */
function configFile(): string
{
    return getenv('PQCA_CONFIG') ?: __DIR__ . '/config/development.json';
}

/**
 * The same configuration, connecting under another environment prefix (another database user).
 * In a deployment, the provisioning service has its own configuration file.
 */
function withDatabase(array $config, string $prefix): array
{
    $config['database']['env_prefix'] = $prefix;
    return $config;
}

/** A UUIDv7. */
function newId(): string
{
    $b = substr(pack('J', (int) (microtime(true) * 1000)), 2) . random_bytes(10);
    $b[6] = chr(0x70 | (ord($b[6]) & 0x0F));
    $b[8] = chr(0x80 | (ord($b[8]) & 0x3F));
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-'
        . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}
