<?php

/**
 * Tasks of amphp.php. This file is also the bootstrap file of its amphp/parallel worker processes,
 * so the classes exist there.
 */

declare(strict_types=1);

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;

require_once __DIR__ . '/handler.php';

/** @implements Task<string, never, never> */
final class PqcaEngineTask implements Task
{
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        return pqca_engine_answer();
    }
}

/**
 * Blocks its worker process for two seconds, as a slow database would block an `Engine` call. The
 * event loop of the server process must keep answering meanwhile.
 *
 * @implements Task<string, never, never>
 */
final class PqcaWaitTask implements Task
{
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        usleep(2_000_000);
        return 'waited pid=' . getmypid() . "\n";
    }
}
