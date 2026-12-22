<?php

/**
 * Protect, search, and open a field: a customer's email address.
 *
 * Setup, done once by the provisioning service: a policy profile for the tenant, a key version, and
 * a field policy. Then the application protects the email before it writes the row, finds the row
 * by email through the blind index, and opens the value it reads back.
 *
 * Everything starts from one configuration file (`config/development.json`). Each part reads its
 * database connection from the environment under its own prefix, so each connects as its own
 * database user with only the rights it needs: `PQCA_POL` (policy administration), `PQCA_PROV`
 * (provisioning), and `PQCA_DB` (the application). The application writes and reads its rows with
 * its own database driver (PDO, for example); here the stored form is kept in a variable.
 *
 * Run: `examples/run.sh fields` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
$org = newId(); // the tenant
$actor = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-1001');

// ---- Setup (once): policy, key version, field policy

// The policy administrator assigns a policy profile to the tenant.
(new Provisioning(withDatabase($config, 'PQCA_POL')))->assignProfile('NIST_FIPS', '2026-01-01', $actor, orgId: $org);

// The provisioning service creates the keys and says how the column is protected.
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
$binding = $provisioning->addKeyVersion('customer-pii', $actor, orgId: $org,
    dsAlgorithm: 'HMAC-SHA512', blindIndexAlgorithm: 'HMAC-SHA512');
echo "key version {$binding['key_version']} of {$binding['key_label']}\n";
$provisioning->upsertFieldPolicy($actor, [
    'service_name' => 'customer-service', 'table_name' => 'customers_example', 'column_name' => 'email',
    'classification' => 'sensitive_searchable', 'key_label' => 'customer-pii',
    'blind_index_mode' => 'standalone',
    'normalization_rule' => 'nfc_trim_lower', // search ignores case and surrounding spaces
]);

// ---- The application: protect, search, open

$engine = new Engine($config);

// Protect the email before writing the row: the stored form goes into the row's columns.
$customer = newId();
$stored = $engine->protectField('customers_example', 'email', [$customer], 'alice@example.com', orgId: $org);

// Find the row by email: one blind index per usable key version.
// SELECT ... WHERE org_id = ? AND email_bi = ANY(?)
$search = $engine->blindIndexQuery('customers_example', 'email', ' Alice@Example.com', orgId: $org);
if (!in_array($stored['blind_index'], $search, true)) {
    throw new RuntimeException('the blind index does not find the row');
}
echo "found customer {$customer} by email\n";

// Open the value read back: the signature is checked before decryption.
$plaintext = $engine->openField('customers_example', 'email', [$customer], $stored);
echo "email: {$plaintext}\n";

// A value moved to another row does not open: the row's key is part of what is signed.
try {
    $engine->openField('customers_example', 'email', [newId()], $stored);
    throw new RuntimeException('a moved value opened');
} catch (PqcaException $e) {
    echo "moved to another row: refused ({$e->reason})\n";
}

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
