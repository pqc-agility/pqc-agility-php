<?php

/**
 * Post-quantum algorithms without a database: ML-DSA-65 signatures and ML-KEM-768 key
 * encapsulation, straight from the core.
 *
 * For applications that keep their own keys, or want one operation without the engine. The engine
 * adds what this leaves to you: key versions, policy, the formats that record which algorithm
 * protected each value, and rotation.
 *
 * Run: `examples/run.sh core` (no database needed).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Core;

$core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);

// ---- ML-DSA-65 (FIPS 204): sign and verify
$key = $core->generateKey('ML-DSA-65');
$message = 'Pay 10.00 EUR to account 12345';
$signature = $core->sign('ML-DSA-65', $key['secret'], $message);
printf("ML-DSA-65: public key %d bytes, signature %d bytes\n", strlen($key['public']), strlen($signature));
echo 'signature valid: ', $core->verify('ML-DSA-65', $key['public'], $message, $signature) ? 'true' : 'false', "\n";
$changed = 'Pay 99.00 EUR to account 12345';
echo 'signature valid for a changed message: ',
    $core->verify('ML-DSA-65', $key['public'], $changed, $signature) ? 'true' : 'false', "\n";

// ---- ML-KEM-768 (FIPS 203): agree on a shared secret
// The receiver publishes a public key; the sender encapsulates a fresh secret to it.
$receiver = $core->generateKey('ML-KEM-768');
$sent = $core->kemEncapsulate('ML-KEM-768', $receiver['public']);
$received = $core->kemDecapsulate('ML-KEM-768', $receiver['secret'], $sent['ciphertext']);
printf("ML-KEM-768: public key %d bytes, ciphertext %d bytes\n", strlen($receiver['public']), strlen($sent['ciphertext']));
printf("both sides hold the same %d-byte secret: %s\n", strlen($sent['shared_secret']),
    $received === $sent['shared_secret'] ? 'true' : 'false');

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
