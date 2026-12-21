<?php

/** Usage: php swoole.php. */

declare(strict_types=1);

use PqcAgility\Core;

require getenv('PQCA_AUTOLOAD');
require __DIR__ . '/handler.php';

$inherited = new Core(PQCA_CONFIG);
$inherited->generateKey('ML-DSA-65'); // The random generator has started before the fork.

$core = null;
$server = new Swoole\Http\Server('0.0.0.0', 18110, SWOOLE_PROCESS);
$server->set(['worker_num' => 4, 'task_worker_num' => 4, 'log_level' => SWOOLE_LOG_WARNING]);
$server->on('workerStart', static function () use (&$core): void {
    $core = new Core(PQCA_CONFIG);
});
$server->on('request', static function ($request, $response) use ($server, &$core, $inherited): void {
    if (($request->server['query_string'] ?? '') === 'engine') {
        // An engine waits for the database: task workers do that without stopping the coroutines.
        $response->end($server->taskCo(['engine'], 10)[0]);
        return;
    }
    // Coroutines of one worker share its handle.
    $answers = new Swoole\Coroutine\Channel(4);
    for ($i = 0; $i < 4; $i++) {
        go(static fn () => $answers->push(pqca_answer($core, $inherited)));
    }
    $text = '';
    for ($i = 0; $i < 4; $i++) {
        $text .= $answers->pop();
    }
    $response->end($text);
});
$server->on('task', static fn ($server, $task, $worker, $data): string => pqca_engine_answer());
$server->start();
