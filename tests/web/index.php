<?php

/** A web request, used by tests/web/run.sh with `ffi.enable=preload`. */

declare(strict_types=1);

use PqcAgility\Core;

header('Content-Type: text/plain');

// The application itself may not use FFI: only the preloaded package may.
try {
    FFI::cdef('int getpid(void);');
    echo "application-ffi=allowed\n";
} catch (FFI\Exception) {
    echo "application-ffi=refused\n";
}

$core = new Core(['config_version' => 1, 'profile' => 'development']);
echo 'digest=', bin2hex($core->digest('SHA-256', 'abc')), "\n";
