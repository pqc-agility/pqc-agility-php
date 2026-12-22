<?php

/**
 * Files: protect a document, open it whole, and detect a changed byte.
 *
 * A protected file (`FILE:v1`) is split into chunks (1 MiB by default), each encrypted with
 * AES-256-CTR; the file is signed once over the list of chunk hashes. Protecting holds at most two
 * chunks in memory, so files of any size stream through. Opening verifies the file signature before
 * anything else, and each chunk before its plaintext is written.
 *
 * In PHP, files use the `Core` form: the application supplies the keys, for example from its own
 * secrets store, and the core needs no database. (Rust also protects files with keys the library
 * resolves itself.) Here the keys are made up on the spot.
 *
 * Run: `examples/run.sh files` (see the README).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PqcAgility\Core;
use PqcAgility\PqcaException;

$core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);

// One key version's keys, as the application's secrets store would hold them.
$binding = ['org_id' => newId(), 'key_label' => 'documents', 'key_version' => 1];
$signingKey = $core->generateKey('ML-DSA-65');
$keys = $core->importFieldKeys(
    ['binding' => $binding, 'status' => 'active', 'cipher' => 'AES-256-CTR', 'mode' => 'symmetric',
     'key_b64' => base64_encode(random_bytes(32))],
    ['binding' => $binding, 'status' => 'active', 'algorithm' => 'ML-DSA-65',
     'public_key_b64' => base64_encode($signingKey['public']), 'secret_b64' => base64_encode($signingKey['secret'])],
);

// ---- Protect a 3 MB document (a file opened with fopen($path, 'rb') works the same way).
$document = '';
for ($i = 0; $i < 3_000_000; $i++) {
    $document .= chr($i % 251);
}
$source = fopen('php://temp', 'w+b');
fwrite($source, $document);
rewind($source);
$protected = fopen('php://temp', 'w+b');
$info = $core->sealFile($keys, newId(), $source, $protected);
printf("protected %d bytes as %d chunks (%d bytes), file %s\n",
    $info['plaintext_length'], $info['chunk_count'], ftell($protected), $info['file_id']);

// ---- Open it: every chunk verifies before its plaintext is written.
$opened = fopen('php://temp', 'w+b');
$core->openFile($keys, $protected, $opened);
echo 'opened: same bytes: ', stream_get_contents($opened, -1, 0) === $document ? 'true' : 'false', "\n";

// ---- Change one byte: the file no longer opens.
$changed = stream_get_contents($protected, -1, 0);
$middle = intdiv(strlen($changed), 2);
$changed[$middle] = chr(ord($changed[$middle]) ^ 1);
$tampered = fopen('php://temp', 'w+b');
fwrite($tampered, $changed);
try {
    $core->openFile($keys, $tampered, fopen('php://temp', 'w+b'));
    throw new RuntimeException('a changed file opened');
} catch (PqcaException $e) {
    echo "one byte changed: refused ({$e->reason})\n";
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
