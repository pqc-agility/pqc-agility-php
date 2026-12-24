<?php

declare(strict_types=1);

// Measures Engine operations through this package, as pqc-agility-rust/benchmarks/run.sh does for
// the C library: the same field (20 bytes, "sensitive, searchable"), the same two sets of
// algorithms, and the same output columns, plus the highest resident memory of a worker in KiB.
//
// Use benchmarks/run.sh, which starts the database. Arguments: database name for the output,
// seconds per measurement, repetition number, workers (processes, forked as php-fpm forks its
// children; each opens its own engine after the fork). Connection settings: PQCA_PROV_* and
// PQCA_DB_*, as for the library; PQCA_LIBRARY is the library.
// SOAK=minutes instead runs rounds (protect, search, open, checked) in each worker at RATE rounds
// a second for that long, and prints each worker's memory once a minute.
// FAILURES=seconds instead runs such rounds in one process at RATE a second while
// pqc-agility-rust/benchmarks/failures.sh breaks the database, and prints once a second the
// correct and failed rounds, the failure reasons (PqcaException::reason) and the slowest round;
// PQCA_BENCH_PHASE names a file holding the current fault, copied into each line.

// The package's classes, without Composer (it has no dependencies at run time).
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'PqcAgility\\')) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
    }
});

use PqcAgility\Actor;
use PqcAgility\Engine;
use PqcAgility\PqcaException;
use PqcAgility\Provisioning;

const PLAIN = 'jane.doe@example.com';
const WARM_UP = 0.5;
const SETS = [['shared_key', null, 'HMAC-SHA512'], ['public_key_envelope', 'X25519MLKEM768', 'ML-DSA-65']];
const OPERATIONS = [
    ['shared_key', 'protect'], ['shared_key', 'open'], ['shared_key', 'search'],
    ['public_key_envelope', 'protect'], ['public_key_envelope', 'open'],
];

function config(string $kind, string $prefix, array $more = []): array
{
    return ['config_version' => 1, 'profile' => 'development', 'io' => 'rust',
        'crypto' => ['core_providers' => ['aws-lc']],
        'database' => ['kind' => $kind, 'env_prefix' => $prefix],
        'secrets' => ['kind' => 'dev_database']] + $more;
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function rssKib(): int
{
    preg_match('/^VmRSS:\s+(\d+)/m', (string) file_get_contents('/proc/self/status'), $m);
    return (int) ($m[1] ?? 0);
}

/** One worker: runs the operation until the time is up; writes "samples|memory" to $out. */
function worker(array $cfg, string $org, string $column, string $operation, int $w, float $lasting, float $startAt, string $out): void
{
    $engine = new Engine($cfg);
    $pk = [(string) $w];
    $stored = $engine->protectField('customers', $column, $pk, PLAIN, $org);
    $run = match ($operation) {
        'protect' => fn () => $engine->protectField('customers', $column, $pk, PLAIN, $org),
        'open' => function () use ($engine, $column, $pk, $stored): void {
            if ($engine->openField('customers', $column, $pk, $stored) !== PLAIN) {
                throw new RuntimeException('wrong value');
            }
        },
        default => fn () => $engine->blindIndexQuery('customers', $column, PLAIN, $org),
    };
    while (microtime(true) < $startAt) {
        usleep(1000);
    }
    $samples = [];
    $start = hrtime(true);
    while (($now = hrtime(true)) - $start < (WARM_UP + $lasting) * 1e9) {
        $run();
        $took = hrtime(true) - $now;
        if ($now - $start >= WARM_UP * 1e9) {
            $samples[] = $took / 1e3;
        }
    }
    file_put_contents($out, implode(',', array_map(fn ($s) => sprintf('%.1f', $s), $samples)) . '|' . rssKib());
    $engine->close();
}

function soakWorker(array $cfg, string $org, int $w, int $minutes, float $rate): void
{
    $engine = new Engine($cfg);
    $column = SETS[$w % 2][0];
    $pk = ["soak-$w"];
    $begin = microtime(true);
    $rounds = $errors = 0;
    for ($minute = 1; $minute <= $minutes; $minute++) {
        $times = [];
        while (microtime(true) - $begin < $minute * 60) {
            $t = hrtime(true);
            try {
                $stored = $engine->protectField('customers', $column, $pk, PLAIN, $org);
                if ($engine->blindIndexQuery('customers', $column, PLAIN, $org) === []) {
                    throw new LogicException('search returned nothing');
                }
                if ($engine->openField('customers', $column, $pk, $stored) !== PLAIN) {
                    throw new LogicException('wrong value');
                }
                $rounds++;
            } catch (LogicException $e) {
                throw $e;
            } catch (Throwable) {
                $errors++;
            }
            $took = (hrtime(true) - $t) / 1e9;
            $times[] = $took * 1e3;
            usleep((int) max(0, (1 / $rate - $took) * 1e6));
        }
        sort($times);
        printf("soak,%d,%s,%d,%d,%d,%.2f,%.2f,%d\n", $w, $column, $minute, $rounds, $errors,
            $times[intdiv(count($times), 2)], $times[intdiv(count($times) * 99, 100)], rssKib());
    }
    $engine->close();
}

/** One process, $seconds long: one line a second, as described at the top. */
function failures(array $cfg, string $org, int $seconds, float $rate): void
{
    $engine = new Engine($cfg);
    $begin = microtime(true);
    $n = 0;
    for ($second = 1; $second <= $seconds; $second++) {
        $ok = 0;
        $reasons = [];
        $slowest = 0.0;
        while (microtime(true) - $begin < $second) {
            $t = hrtime(true);
            $column = SETS[$n % 2][0];
            $pk = ["failures-$n"];
            $n++;
            try {
                $stored = $engine->protectField('customers', $column, $pk, PLAIN, $org);
                if ($engine->openField('customers', $column, $pk, $stored) !== PLAIN) {
                    throw new LogicException('wrong value');
                }
                $ok++;
            } catch (PqcaException $e) {
                $reasons[$e->reason] = ($reasons[$e->reason] ?? 0) + 1;
            }
            $took = (hrtime(true) - $t) / 1e9;
            $slowest = max($slowest, $took * 1e3);
            usleep((int) max(0, (1 / $rate - $took) * 1e6));
        }
        $list = implode(';', array_map(fn ($r, $c) => "$r:$c", array_keys($reasons), $reasons));
        $phaseFile = getenv('PQCA_BENCH_PHASE');
        $phase = $phaseFile && is_readable($phaseFile) ? trim((string) file_get_contents($phaseFile)) : '';
        printf("%d,%s,%d,%d,%s,%.0f,%d\n", $second, $phase, $ok, array_sum($reasons), $list, $slowest, rssKib());
    }
    $engine->close();
}

/** Forks $workers children running $body($w); returns true if all of them exited with 0. */
function forkAll(int $workers, callable $body): bool
{
    $children = [];
    for ($w = 0; $w < $workers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $body($w);
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, "worker $w: " . $e->getMessage() . "\n");
                exit(1);
            }
        }
        $children[] = $pid;
    }
    $ok = true;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        $ok = $ok && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
    }
    return $ok;
}

[, $database, $lasting, $repetition, $workers] = $argv;
$lasting = (float) $lasting;
$workers = (int) $workers;
$kind = str_starts_with($database, 'PostgreSQL') ? 'postgresql' : 'mysql';
$org = uuid();
$service = 'bench-' . uuid();
$actor = new Actor(uuid(), uuid(), 'BENCH');
$prov = new Provisioning(config($kind, 'PQCA_PROV', ['provisioning' => ['enforce_policy' => false]]));
foreach (SETS as [$column, $kem, $signature]) {
    $prov->addKeyVersion($column, $actor, $org, 'AES-256-CTR', $signature, $kem, 'HMAC-SHA512');
    $prov->upsertFieldPolicy($actor, ['service_name' => $service, 'table_name' => 'customers',
        'column_name' => $column, 'classification' => 'sensitive_searchable', 'key_label' => $column,
        'blind_index_mode' => 'standalone', 'normalization_rule' => 'nfc_trim_lower']);
}
$prov->close(); // no handle is open in the parent when it forks
$cfg = config($kind, 'PQCA_DB', ['service_name' => $service]);

if (getenv('FAILURES')) {
    failures($cfg, $org, (int) getenv('FAILURES'), (float) (getenv('RATE') ?: 50));
    exit(0);
}
if (getenv('SOAK')) {
    $ok = forkAll($workers, fn (int $w) => soakWorker($cfg, $org, $w, (int) getenv('SOAK'), (float) (getenv('RATE') ?: 60)));
    exit($ok ? 0 : 1);
}
$language = 'PHP ' . PHP_VERSION . ' (processes)';
foreach (OPERATIONS as [$column, $operation]) {
    $dir = sys_get_temp_dir() . '/pqca-bench-' . getmypid();
    @mkdir($dir);
    $startAt = microtime(true) + 1.0;
    $ok = forkAll($workers, fn (int $w) => worker($cfg, $org, $column, $operation, $w, $lasting, $startAt, "$dir/$w"));
    if (!$ok) {
        exit(1);
    }
    $us = [];
    $memory = 0;
    for ($w = 0; $w < $workers; $w++) {
        [$samples, $rss] = explode('|', (string) file_get_contents("$dir/$w"));
        array_push($us, ...array_map('floatval', explode(',', $samples)));
        $memory = max($memory, (int) $rss);
        unlink("$dir/$w");
    }
    rmdir($dir);
    sort($us);
    $at = fn (int $p) => $us[intdiv((count($us) - 1) * $p, 100)];
    printf("%s,%s,%s,%s,%d,%s,%.0f,%.0f,%.0f,%.0f,%d\n", $database, $language, $column, $operation,
        $workers, $repetition, count($us) / $lasting, $at(50), $at(95), $at(99), $memory);
}
