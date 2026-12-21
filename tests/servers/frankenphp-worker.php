<?php

/** A FrankenPHP worker: one handle per thread, reused for every request. The package is preloaded. */

declare(strict_types=1);

use PqcAgility\Core;

require __DIR__ . '/handler.php';

$core = new Core(PQCA_CONFIG);
$handle = static function () use ($core): void {
    header('Content-Type: text/plain');
    echo pqca_answer($core);
};
while (frankenphp_handle_request($handle)) {
}
