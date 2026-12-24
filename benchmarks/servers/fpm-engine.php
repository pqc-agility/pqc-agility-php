<?php

/**
 * The `?engine` page of tests/servers under PHP-FPM (benchmarks/servers.sh): the same work as the
 * long-running servers, but PHP-FPM keeps nothing between requests, so each request opens its
 * own Engine and database connection.
 */

declare(strict_types=1);

require __DIR__ . '/../../tests/servers/handler.php';

header('Content-Type: text/plain');
echo pqca_engine_answer();
