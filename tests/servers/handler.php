<?php

/**
 * Answers one request of a long-running server (tests/servers): `$core` belongs to the worker and
 * is reused for every request; `$inherited`, if any, was opened before the server started its workers.
 */

declare(strict_types=1);

use PqcAgility\Core;
use PqcAgility\PqcaException;

const PQCA_CONFIG = ['config_version' => 1, 'profile' => 'development'];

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
