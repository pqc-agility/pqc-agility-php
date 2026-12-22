<?php

/**
 * Messages between two organizations: a bank sends a payment instruction to a partner bank.
 *
 * The message travels as a `WIRE:v1` envelope: the payload is encrypted to the receiver's public key
 * (key encapsulation with X25519MLKEM768, a post-quantum hybrid) and signed with the sender's
 * ML-DSA-65 key. The receiver checks the signature, the endpoint the message was meant for, and that
 * it has not seen the message before (replay protection), then decrypts.
 *
 * Each organization publishes its public keys and registers the other as a counterparty with a
 * channel policy. Both organizations share one database here; in practice each runs its own and
 * exchanges public keys out of band.
 *
 * Run: `examples/run.sh messages` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

const ENDPOINT = 'POST /v1/payments';

$config = json_decode(file_get_contents(configFile()), true, flags: JSON_THROW_ON_ERROR);
[$sender, $receiver] = [newId(), newId()];
$actor = new Actor(actorId: newId(), correlationId: newId(), requestRef: 'CHG-1005');

// ---- Setup (once): each organization's own keys
$admin = new Provisioning(withDatabase($config, 'PQCA_POL'));
foreach ([$sender, $receiver] as $org) {
    $admin->assignProfile('NIST_FIPS', '2026-01-01', $actor, orgId: $org);
}
$provisioning = new Provisioning(withDatabase($config, 'PQCA_PROV'));
// The sender signs with "payments-out"; the receiver decrypts with "payments-in".
$signing = $provisioning->addKeyVersion('payments-out', $actor, orgId: $sender, dsAlgorithm: 'ML-DSA-65');
$receiving = $provisioning->addKeyVersion('payments-in', $actor, orgId: $receiver,
    kemAlgorithm: 'X25519MLKEM768', dsAlgorithm: 'ML-DSA-65');

// ---- Each organization publishes its public keys (sent to the other out of band).
$engine = new Engine($config);
$senderKeys = $engine->publicKeys('payments-out', $signing['key_version'], orgId: $sender);
$receiverKeys = $engine->publicKeys('payments-in', $receiving['key_version'], orgId: $receiver);

// ---- Each registers the other, imports its public keys, and sets the channel policy.
$toReceiver = $provisioning->registerCounterparty($receiver, 'Receiver Bank', $actor, orgId: $sender);
$provisioning->importCounterpartyKeys($toReceiver, 'payments-in', $receiving['key_version'], $actor,
    encryption: $receiverKeys['encryption']);
$fromSender = $provisioning->registerCounterparty($sender, 'Sender Bank', $actor, orgId: $receiver);
$provisioning->importCounterpartyKeys($fromSender, 'payments-out', $signing['key_version'], $actor,
    signature: $senderKeys['signature']);
foreach ([[$sender, $toReceiver, 'outbound'], [$receiver, $fromSender, 'inbound']] as [$org, $counterparty, $direction]) {
    $provisioning->upsertWireChannelPolicy($actor, [
        'org_id' => $org, 'counterparty_id' => $counterparty, 'channel' => 'b2b', 'direction' => $direction,
        'signer_key_label' => 'payments-out', 'recipient_key_label' => 'payments-in',
        'replay_window_seconds' => 300,
    ]);
}

// ---- The sender seals a message for the receiver.
$envelope = $engine->sealWire('b2b', $sender, '{"amount":"10.00","currency":"EUR"}',
    counterpartyId: $toReceiver, messageId: newId(), endpoint: ENDPOINT);
printf("envelope: %d bytes of JSON\n", strlen($envelope));

// ---- The receiver opens it at the endpoint it was meant for.
$opened = $engine->openWire($envelope, 'b2b', $receiver, endpoint: ENDPOINT);
$who = $opened['sender_org_id'] === $sender ? 'the sender bank' : 'someone else';
echo "from {$who}: {$opened['payload']}\n";

// The same message again is a replay; at another endpoint it is out of context.
foreach (['sent again' => ENDPOINT, 'at another endpoint' => 'POST /v1/refunds'] as $label => $endpoint) {
    try {
        $engine->openWire($envelope, 'b2b', $receiver, endpoint: $endpoint);
        throw new RuntimeException("a message opened {$label}");
    } catch (PqcaException $e) {
        echo "{$label}: refused ({$e->reason})\n";
    }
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
