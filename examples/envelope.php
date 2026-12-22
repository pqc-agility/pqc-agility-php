<?php

/**
 * The public-key envelope: a customer's date of birth protected for a reader.
 *
 * Each value gets its own data key by X25519MLKEM768 key encapsulation (a post-quantum hybrid), is
 * encrypted with AES-256-CTR, and is signed with ML-DSA-65. Protecting needs only the public key and
 * the signing key; opening needs the private key.
 *
 * So a writer, such as an ingestion service, can be refused the private key by the secrets store (a
 * Vault, OpenBao, or AWS access policy on its path) and still protect values. If the writer is
 * broken into, the stored values cannot be read with what it holds. The development secrets store
 * used here is one table, so this example runs writer and reader as one service.
 *
 * Run: `examples/run.sh envelope` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\Provisioning;

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
$org = newId();
$actor = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-1002');

// ---- Setup (once)
(new Provisioning(withDatabase($config, 'PQCA_POL')))->assignProfile('NIST_FIPS', '2026-01-01', $actor, orgId: $org);
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
$provisioning->addKeyVersion('customer-intake', $actor, orgId: $org,
    // The public-key envelope: a key pair instead of a shared encryption key.
    kemAlgorithm: 'X25519MLKEM768', dsAlgorithm: 'ML-DSA-65');
$provisioning->upsertFieldPolicy($actor, [
    'service_name' => 'customer-service', 'table_name' => 'customers_example',
    'column_name' => 'date_of_birth', 'classification' => 'sensitive', 'key_label' => 'customer-intake',
    'blind_index_mode' => 'none',
]);

// ---- Protect (what the writer does) and open (what the reader does)
$engine = new Engine($config);
$row = [newId()];
$stored = $engine->protectField('customers_example', 'date_of_birth', $row, '1990-04-17', orgId: $org);
// The stored value carries its key encapsulation (1,120 bytes for X25519MLKEM768) and the
// ML-DSA-65 signature (3,309 bytes), encoded as text.
printf("stored: value %d characters, signature %d characters\n", strlen($stored['ciphertext']), strlen($stored['signature']));
$opened = $engine->openField('customers_example', 'date_of_birth', $row, $stored);
echo "date of birth: {$opened}\n";

// Every value has its own data key: the same date protected twice looks different.
$again = $engine->protectField('customers_example', 'date_of_birth', $row, '1990-04-17', orgId: $org);
echo 'same date, different stored value: ', $again['ciphertext'] !== $stored['ciphertext'] ? 'true' : 'false', "\n";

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
