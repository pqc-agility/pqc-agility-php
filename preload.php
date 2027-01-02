<?php

/**
 * Preloads this package, so that web requests can use it with PHP's default `ffi.enable=preload`:
 * only preloaded files may then use FFI, not the rest of the application.
 *
 *     opcache.preload=/path/to/vendor/pqc-agility/pqc-agility/preload.php
 *     opcache.preload_user=www-data
 *
 * It opens no handle: handles belong to the request or worker that uses them.
 */

declare(strict_types=1);

foreach (['PqcaException', 'Actor', 'Library', 'Handle', 'Backends', 'FileSteps', 'Engine', 'Provisioning', 'Core'] as $class) {
    require_once __DIR__ . "/src/{$class}.php";
}
