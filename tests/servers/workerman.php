<?php

/** Usage: php workerman.php start. Needs workerman/workerman in the autoloader of PQCA_AUTOLOAD. */

declare(strict_types=1);

use PqcAgility\Core;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

require getenv('PQCA_AUTOLOAD');
require __DIR__ . '/handler.php';

$inherited = new Core(PQCA_CONFIG);
$inherited->generateKey('ML-DSA-65'); // The random generator has started before the fork.

$server = new Worker('http://0.0.0.0:18110');
$server->count = 4;
$server->onWorkerStart = static function (Worker $worker): void {
    $worker->core = new Core(PQCA_CONFIG);
};
$server->onMessage = static function (TcpConnection $connection, Request $request) use ($server, $inherited): void {
    $connection->send($request->queryString() === 'engine'
        ? pqca_engine_answer()
        : pqca_answer($server->core, $inherited));
};
Worker::$pidFile = sys_get_temp_dir() . '/pqca-workerman.pid';
Worker::$logFile = sys_get_temp_dir() . '/pqca-workerman.log';
Worker::runAll();
