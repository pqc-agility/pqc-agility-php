<?php

/**
 * Answers one request of a long-running server (tests/servers): `$core` belongs to the worker and
 * is reused for every request; `$inherited`, if any, was opened before the server started its workers.
 */

declare(strict_types=1);

use PqcAgility\Core;
use PqcAgility\Engine;
use PqcAgility\PqcaException;

const PQCA_CONFIG = ['config_version' => 1, 'profile' => 'development'];

/** One engine per process or thread, with the settings of tests/web/setup.php. */
function pqca_engine_answer(): string
{
    static $engine = null;
    static $worker = null;
    $engine ??= new Engine(json_decode(base64_decode(getenv('PQCA_WEB_CONFIG')), true));
    $worker ??= getmypid() . '-' . bin2hex(random_bytes(4));
    $start = hrtime(true);
    try {
        $row = [bin2hex(random_bytes(8))];
        $email = 'user' . random_int(1, 1_000_000) . '@example.com';
        $stored = $engine->protectField('customers', 'email', $row, $email, getenv('PQCA_WEB_ORG'));
        $result = $engine->openField('customers', 'email', $row, $stored) === $email ? 'ok' : 'failed';
    } catch (PqcaException $e) {
        $result = 'error ' . $e->getMessage();
    }
    return sprintf("%s worker=%s ms=%.1f\n", $result, $worker, (hrtime(true) - $start) / 1e6);
}

function pqca_answer(Core $core, ?Core $inherited = null): string
{
    $fork = 'none';
    if ($inherited !== null) {
        try {
            $inherited->digest('SHA-256', 'abc');
            $fork = 'used';
        } catch (PqcaException $e) {
            $fork = $e->reason;
        }
    }
    try {
        FFI::cdef('int getpid(void);');
        $ffi = 'allowed';
    } catch (FFI\Exception) {
        $ffi = 'refused';
    }
    $kem = $core->generateKey('X25519MLKEM768');
    $sent = $core->kemEncapsulate('X25519MLKEM768', $kem['public']);
    $same = $core->kemDecapsulate('X25519MLKEM768', $kem['secret'], $sent['ciphertext']) === $sent['shared_secret'];
    static $worker = null; // One per process, or per thread.
    $worker ??= getmypid() . '-' . bin2hex(random_bytes(4));
    return ($same ? 'ok' : 'failed') . ' worker=' . $worker . ' key=' . hash('sha256', $kem['public'])
        . " inherited={$fork} application-ffi={$ffi} server=" . PHP_SAPI . "\n";
}
