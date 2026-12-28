<?php

/** A web request of an application that loads the package with Composer, without preloading it. */

declare(strict_types=1);

use PqcAgility\Core;
use PqcAgility\PqcaException;

require __DIR__ . '/../../vendor/autoload.php';

header('Content-Type: text/plain');
try {
    $core = new Core(['config_version' => 1, 'profile' => 'development']);
    echo 'digest=', bin2hex($core->digest('SHA-256', 'abc')), "\n";
} catch (PqcaException $e) {
    echo $e->getMessage(), "\n";
}
