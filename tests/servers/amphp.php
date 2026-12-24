<?php

/**
 * Usage: php amphp.php. Needs amphp/http-server and amphp/parallel in the autoloader of PQCA_AUTOLOAD.
 *
 * Four server processes share the port, each with its own Revolt event loop. A `Core` (no I/O)
 * answers on the event loop. An `Engine` waits for the database, and a PHP FFI call does not give
 * the event loop back while it waits, so engine calls go to amphp/parallel worker processes: one
 * `Engine` per worker process.
 */

declare(strict_types=1);

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use Amp\Socket\BindContext;
use PqcAgility\Core;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

require getenv('PQCA_AUTOLOAD');
require_once __DIR__ . '/amphp-tasks.php';

$inherited = new Core(PQCA_CONFIG);
$inherited->generateKey('ML-DSA-65'); // The random generator has started before the fork.

function pqca_amphp_serve(Core $inherited): void
{
    $core = new Core(PQCA_CONFIG);
    $pool = new ContextWorkerPool(2, new ContextWorkerFactory(__DIR__ . '/amphp-tasks.php'));
    // AMPHP allows 10 connections per client address by default; behind a proxy, or for a load test
    // from one address, raise it (benchmarks/servers.sh sets 1000).
    $server = SocketHttpServer::createForDirectAccess(
        new NullLogger(),
        enableCompression: false,
        connectionLimitPerIp: (int) (getenv('PQCA_AMPHP_CONNECTIONS_PER_IP') ?: 10),
    );
    $server->expose('0.0.0.0:18110', (new BindContext())->withReusePort()->withTcpNoDelay());
    $server->start(new ClosureRequestHandler(
        static function (Request $request) use ($core, $inherited, $pool): Response {
            $text = match ($request->getUri()->getQuery()) {
                'engine' => $pool->submit(new PqcaEngineTask())->await(),
                'wait' => $pool->submit(new PqcaWaitTask())->await(),
                default => pqca_answer($core, $inherited),
            };
            return new Response(200, ['content-type' => 'text/plain'], $text);
        },
    ), new DefaultErrorHandler());
    EventLoop::run();
}

for ($i = 0; $i < 4; $i++) {
    $pid = pcntl_fork();
    if ($pid === -1) {
        exit(1);
    }
    if ($pid === 0) {
        pqca_amphp_serve($inherited);
        exit(0);
    }
}
while (pcntl_wait($status) > 0) {
    // The server processes run until the container stops.
}
