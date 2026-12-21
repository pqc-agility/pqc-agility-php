<?php

/** A web request that protects, searches, and opens a field in PostgreSQL; used by tests/web/fpm.sh. */

declare(strict_types=1);

use PqcAgility\Engine;

header('Content-Type: text/plain');
$start = hrtime(true);
$ms = static function () use (&$start): string {
    $now = hrtime(true);
    $text = sprintf('%.1f', ($now - $start) / 1e6);
    $start = $now;
    return $text;
};

$org = getenv('PQCA_WEB_ORG');
$engine = new Engine(json_decode(base64_decode(getenv('PQCA_WEB_CONFIG')), true));
$open = $ms();
$row = [bin2hex(random_bytes(8))];
$email = 'user' . random_int(1, 1_000_000) . '@example.com';
$stored = $engine->protectField('customers', 'email', $row, $email, $org);
$first = $ms();
$found = in_array($stored['blind_index'], $engine->blindIndexQuery('customers', 'email', $email, $org), true);
$ms();
$opened = $engine->openField('customers', 'email', $row, $stored) === $email;
$next = $ms();
echo $found && $opened ? 'ok' : 'failed', " open={$open} first={$first} next={$next}\n";
