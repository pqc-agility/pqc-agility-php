<?php

/**
 * Erasure with per-data-subject keys (Mode C): a customer asks to be forgotten.
 *
 * Each customer's values are protected under their own key, wrapped by a key-encryption key.
 * Destroying the customer's key makes every copy of those values unreadable, including copies in
 * backups and replicas, without finding and deleting each one.
 *
 * Retention rules come first: here the marketing email can be erased at once, while the tax ID must
 * be kept for anti-money-laundering record keeping until 2031. The erasure request erases what it
 * can now and defers the rest; a scheduled job (`processDue`) completes it later. A legal hold keeps
 * every label until it is released.
 *
 * The erasure service runs under its own database user (`PQCA_ERASE`). Running services hold
 * resolved keys for `cache.key_ttl_seconds` (default 300), so an erasure takes effect in them within
 * that time; this example sets 0 so the effect shows at once.
 *
 * Run: `examples/run.sh erasure` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\Erasure;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
$config['cache'] = ['key_ttl_seconds' => 0];
$org = newId();
$actor = fn (string $reference): Actor => new Actor(actorId: newId(), correlationId: newId(), requestRef: $reference);

// ---- Setup (once): one label per category of personal data, each with a key-encryption key
(new Provisioning(withDatabase($config, 'PQCA_POL')))->assignProfile('NIST_FIPS', '2026-01-01', $actor('CHG-1003'), orgId: $org);
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
foreach (['marketing-pii' => 'newsletter_email', 'kyc-pii' => 'tax_id'] as $label => $column) {
    $provisioning->addKeyVersion($label, $actor('CHG-1003'), orgId: $org, dsAlgorithm: 'HMAC-SHA512',
        subjectKek: true); // wraps each customer's own key
    $provisioning->upsertFieldPolicy($actor('CHG-1003'), [
        'service_name' => 'customer-service', 'table_name' => 'customers', 'column_name' => $column,
        'classification' => 'sensitive', 'key_label' => $label,
        'data_subject_scope' => true, // one key per customer
    ]);
}

// ---- The application protects the customer's values under the customer's own keys
$engine = new Engine($config);
$customer = newId(); // the data subject
$email = $engine->protectSubjectField('customers', 'newsletter_email', [$customer], 'alice@example.com',
    dataSubjectId: $customer, orgId: $org);
$taxId = $engine->protectSubjectField('customers', 'tax_id', [$customer], 'ABCDE1234F',
    dataSubjectId: $customer, orgId: $org);
$opens = function (string $column, array $value) use ($engine, $customer): string {
    try {
        return $engine->openSubjectField('customers', $column, [$customer], $value, dataSubjectId: $customer);
    } catch (PqcaException $e) {
        return "refused ({$e->reason})";
    }
};

// This example moves time forward to 2032, so its erasure service allows simulated dates. Never
// set allow_simulated_dates where erasure runs on real data.
$erasure = new Erasure(['erasure' => ['allow_simulated_dates' => true]] + withDatabase($config, 'PQCA_ERASE'));

// ---- A legal hold keeps everything; released, erasure can go ahead
$hold = $erasure->setLegalHold($customer, 'Litigation hold LH-12', $actor('LH-12'), orgId: $org);
$decision = $erasure->requestErasureAllLabels($customer, 'DSR-2026-000', '2026-12-22', $actor('DSR-2026-000'), orgId: $org);
echo "legal hold {$hold['legal_hold_id']} on {$hold['keys']} keys: erased now ", json_encode($decision['erased']), "\n";
$erasure->cancelRequest($decision['request_id'], 'superseded', $actor('DSR-2026-000'));
$erasure->releaseLegalHold($customer, $hold['legal_hold_id'], $actor('LH-12'), orgId: $org);

// ---- The erasure service: retention first, then the customer's request
$operator = $actor('DSR-2026-001');
$erasure->setRetention($customer, 'AML record keeping', $operator, orgId: $org, keyLabel: 'kyc-pii',
    until: '2031-12-31');
$decision = $erasure->requestErasureAllLabels($customer, 'DSR-2026-001', '2026-12-22', $operator, orgId: $org);
echo 'erased now: ', json_encode($decision['erased']), "\n";
foreach ($decision['deferred'] as $d) {
    echo "kept: {$d['key_label']} until ", $d['until'] ?? 'its retention ends', "\n";
}

// The marketing email no longer opens; the tax ID still does.
echo 'newsletter email: ', $opens('newsletter_email', $email), "\n";
if (!str_starts_with($opens('newsletter_email', $email), 'refused')) {
    throw new RuntimeException('an erased value opened');
}
echo 'tax ID: ', $opens('tax_id', $taxId), "\n";

// In production, a daily job runs processDueToday(...) (today's date in the library's time_zone) over
// every pending request and reports the labels it erased, so the application can clear their blind
// indexes. A shared database may hold other pending requests, so this example processes only its
// own: the same request again, dated the first day after the retention ends, returns the existing
// request and erases the rest. A request passes today's date (erasure.today()): a later day is
// refused, as it would erase data early. This example moves time forward to 2032, so it asks for
// that explicitly.
$done = $erasure->requestErasureAllLabels($customer, 'DSR-2026-001', '2032-01-01', $operator, orgId: $org, simulateFutureDate: true);
echo 'erased on 2032-01-01: ', json_encode($done['erased']), "\n";
echo 'tax ID: ', $opens('tax_id', $taxId), "\n";
if (!str_starts_with($opens('tax_id', $taxId), 'refused')) {
    throw new RuntimeException('an erased value opened');
}

// ---- Evidence: a signed checkpoint of the erasure event chain
// Every erasure and hold is an event in a hash chain. A checkpoint signs the chain's position with
// a key the database cannot use, so someone with database access cannot rebuild or shorten the
// chain unnoticed. In production the signer is a KMS key (audit_checkpoints.signer) and the trusted
// public keys come from configuration; this example generates a key file for itself.
$key = (new Provisioning(withDatabase($config, 'PQCA_PROV')))->generateCheckpointKey();
$path = tempnam(sys_get_temp_dir(), 'pqca-cp');
chmod($path, 0600);
file_put_contents($path, $key['key_file']);
try {
    $evidence = new Erasure(withDatabase($config, 'PQCA_ERASE') + ['audit_checkpoints' => [
        'signer' => ['kind' => 'key_file', 'path' => $path],
        'trusted_keys' => [$key['signer_key_id'] => $key['public_key_b64']],
    ]]);
    $checkpoint = $evidence->writeErasureCheckpoint(); // keep a copy outside the database
    $report = $evidence->verifyEventChainWithCheckpoints([$checkpoint]);
    echo "erasure event chain intact: {$report['events']} events, {$report['checkpoints_checked']} checkpoint checked\n";
} finally {
    unlink($path);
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
