<?php

/**
 * Key rotation: move a column's values from key version 1 to version 2, with a second person's
 * approval, checks before cutover, and version 1 disabled at the end.
 *
 * 1. The provisioning service adds version 2. New values are protected under it at once; version 1
 *    moves to verify-and-decrypt only, so existing values still open.
 * 2. A rotation job is planned, approved by a second person (nobody approves their own job), and
 *    started.
 * 3. A worker re-protects the existing values under version 2, in batches. Here the rows are rotated
 *    in place, in the application table; the blueprint's main workflow (Section 11) reads from a
 *    replica and writes to a new database (`targetEnvPrefix`).
 * 4. Validation reads every value back, checks it is under version 2, verifies and opens it,
 *    compares it with the source, and checks that its blind index still finds the row.
 * 5. The checks are recorded, validation is completed, and the job cuts over: version 1 becomes
 *    disabled, and a value still under it no longer opens.
 *
 * The application writes and reads its own rows with its database driver (here PDO, connected as the
 * application's user, `PQCA_DB`). Running services hold resolved keys for `cache.key_ttl_seconds`
 * (default 300); this example sets 0 so each step shows at once.
 *
 * Run: `examples/run.sh rotation` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

const TABLE = 'customers_example';
// Where the values live: the email column of the customer table, with its signature and blind index
// columns next to it, and the row's key label and version columns.
const LAYOUT = ['kind' => 'inline', 'table' => TABLE, 'pk_columns' => ['customer_id'],
    'fields' => [['column' => 'email', 'searchable' => true]]];

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
$config['cache'] = ['key_ttl_seconds' => 0];
$org = newId();
$planner = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-2001');
$approver = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-2001');

// ---- Setup: version 1 of the key, the field policy, and five customers under version 1
(new Provisioning(withDatabase($config, 'PQCA_POL')))->assignProfile('NIST_FIPS', '2026-01-01', $planner, orgId: $org);
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
$key = ['dsAlgorithm' => 'HMAC-SHA512', 'blindIndexAlgorithm' => 'HMAC-SHA512'];
$v1 = $provisioning->addKeyVersion('contact-pii', $planner, $org, ...$key);
$provisioning->upsertFieldPolicy($planner, [
    'service_name' => 'customer-service', 'table_name' => TABLE, 'column_name' => 'email',
    'classification' => 'sensitive_searchable', 'key_label' => 'contact-pii',
    'blind_index_mode' => 'standalone', 'normalization_rule' => 'nfc_trim_lower',
]);

$engine = new Engine($config);
$db = connect('PQCA_DB');
$insert = $db->prepare(
    'INSERT INTO app_service_example.customers_example (customer_id, org_id, display_name, email, email_ds, '
    . 'email_bi, key_label, key_version, created_datetime, created_datetime_epoch) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, now() AT TIME ZONE \'UTC\', CAST(EXTRACT(EPOCH FROM now()) * 1000000 AS bigint))'
);
$customers = [];
foreach (['alice@example.com', 'bob@example.com', 'chen@example.com', 'dana@example.com', 'eve@example.com'] as $i => $email) {
    $customer = newId();
    $stored = $engine->protectField(TABLE, 'email', [$customer], $email, orgId: $org);
    $insert->execute([$customer, $org, "Customer {$i}", $stored['ciphertext'], $stored['signature'],
        $stored['blind_index'], $stored['key_label'], $stored['key_version']]);
    $customers[] = $customer;
}
echo count($customers), " customers under version {$v1['key_version']} of {$v1['key_label']}\n";
// Kept to show at the end that a value still under version 1 no longer opens.
$before = read($db, $customers[0]);

// ---- 1. Version 2
$v2 = $provisioning->addKeyVersion('contact-pii', $planner, $org, ...$key);
echo "version {$v2['key_version']} added; version 1 is verify-and-decrypt only\n";

// ---- 2. The rotation job, approved by a second person
$job = $provisioning->planRotation('contact-pii', $v1['key_version'], $v2['key_version'],
    'postgresql://customer-service', 'postgresql://customer-service', $planner, orgId: $org);
try {
    $provisioning->approveRotation($job, $planner);
    throw new RuntimeException('self-approval was not refused');
} catch (PqcaException $e) {
    echo "approval by the planner: refused ({$e->reason})\n";
}
$provisioning->approveRotation($job, $approver);
$provisioning->startRotation($job, $planner);
echo "rotation job {$job} approved and started\n";

// ---- 3. Re-protect the values under version 2, two per batch
$after = null;
$rotated = 0;
do {
    $progress = $engine->rotateBatch(LAYOUT, TABLE, 'email', $v2['key_version'], orgId: $org, after: $after, limit: 2);
    if ($progress['failed'] !== []) {
        throw new RuntimeException('not rotated: ' . json_encode($progress['failed']));
    }
    $rotated += $progress['rotated'];
    $after = $progress['next_after'];
} while (!$progress['done']);
echo "{$rotated} values rotated to version {$v2['key_version']}\n";

// ---- 4. Validate before cutover: the report so far goes back in with each batch
$report = null;
$after = null;
do {
    $result = $engine->validateBatch(LAYOUT, TABLE, 'email', $v2['key_version'], report: $report, orgId: $org,
        after: $after, limit: 2);
    $report = $result['report'];
    $after = $report['next_after'];
} while (!$report['done']);
$checks = $result['checks'];
foreach ($checks as $c) {
    echo "check {$c['check_type']}: expected {$c['expected']}, actual {$c['actual']}, ",
        $c['passed'] ? 'passed' : 'FAILED', "\n";
}

// ---- 5. Record the checks, complete validation, cut over
$provisioning->recordChecks($job, TABLE, $checks, $planner);
if (!$provisioning->completeValidation($job, $planner)) {
    throw new RuntimeException('validation failed; the job does not cut over');
}
$provisioning->cutOver($job, 'validated rotation', $planner);
echo "cut over: version 1 is disabled\n";

// A rotated value opens under version 2, and is still found by its email.
$now = read($db, $customers[0]);
$plaintext = $engine->openField(TABLE, 'email', [$customers[0]], $now);
$search = $engine->blindIndexQuery(TABLE, 'email', 'Alice@Example.com', orgId: $org);
$find = $db->prepare('SELECT customer_id::text FROM app_service_example.customers_example WHERE org_id = ? '
    . 'AND email_bi IN (' . implode(', ', array_fill(0, count($search), '?')) . ')');
$find->execute([$org, ...$search]);
$found = $find->fetchAll(PDO::FETCH_COLUMN) === [$customers[0]];
echo "version {$now['key_version']}: {$plaintext} (found by email: ", $found ? 'true' : 'false', ")\n";
// The copy taken under version 1 no longer opens.
try {
    $engine->openField(TABLE, 'email', [$customers[0]], $before);
    throw new RuntimeException('a value under the disabled version opened');
} catch (PqcaException $e) {
    echo "version 1 value: refused ({$e->reason})\n";
}

/**
 * The application's own connection, from the same settings as the library's (`{prefix}_HOST`,
 * `_PORT`, `_USER`, `_PASSWORD`, `_CA_FILE`), over verified TLS.
 */
function connect(string $prefix): PDO
{
    $env = fn (string $k): string => (string) getenv("{$prefix}_{$k}");
    $database = getenv("{$prefix}_DATABASE") ?: 'pqca';
    return new PDO(
        "pgsql:host={$env('HOST')};port={$env('PORT')};dbname={$database};sslmode=verify-full;sslrootcert={$env('CA_FILE')}",
        $env('USER'),
        $env('PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/** The stored form of a customer's email, as the application reads it from its row. */
function read(PDO $db, string $customer): array
{
    $q = $db->prepare('SELECT org_id::text AS org_id, key_label, key_version, email AS ciphertext, '
        . 'email_ds AS signature, email_bi AS blind_index FROM app_service_example.customers_example '
        . 'WHERE customer_id = ?');
    $q->execute([$customer]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $row['key_version'] = (int) $row['key_version'];
    return $row;
}

/** The configuration file: `PQCA_CONFIG`, or the development example next to this file. */
function configFile(): string
{
    return getenv('PQCA_CONFIG') ?: __DIR__ . '/config/development.json';
}

/**
 * The same configuration, connecting under another environment prefix (another database user).
 * In a deployment, each service has its own configuration file.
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
