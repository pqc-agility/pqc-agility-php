<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\Library;
use PqcAgility\PqcaException;

/**
 * Misuse of handles must raise an error, never crash: clones, serialization, use after close,
 * double close, another kind's functions, invented numbers, strings freed twice or not the
 * library's, and use in a forked child. The library checks every handle number (C ABI 2).
 */
final class HandlesTest extends TestCase
{
    use Support;

    private const CONFIG = ['config_version' => 1, 'profile' => 'development'];

    /** @return array{int, array<string, mixed>} the status and the response or error */
    private static function rawCall(string $kind, int $handle, string $operation): array
    {
        $ffi = Library::ffi();
        $response = $ffi->new('char *');
        $error = $ffi->new('char *');
        $code = $ffi->{"pqca_{$kind}_call"}($handle, $operation, '{}', \FFI::addr($response), \FFI::addr($error));
        $text = Library::take($code === Library::OK ? $response : $error);
        Library::take($code === Library::OK ? $error : $response);
        return [$code, json_decode($text ?? '{}', true)];
    }

    private static function number(Core $core): int
    {
        return (new \ReflectionProperty(\PqcAgility\Handle::class, 'handle'))->getValue($core);
    }

    public function testClonesAndSerializationAreRefused(): void
    {
        $core = new Core(self::CONFIG);
        try {
            clone $core;
            self::fail('cloned');
        } catch (\Error) {
        }
        $this->expectException(\LogicException::class);
        serialize($core);
    }

    public function testUseAfterCloseAndDoubleClose(): void
    {
        $core = new Core(self::CONFIG);
        $number = self::number($core);
        $core->close();
        $core->close();
        $this->assertReason('closed', fn () => $core->randomBytes(8));
        [$code, $error] = self::rawCall('core', $number, 'operations');
        self::assertSame([1, 'closed'], [$code, $error['reason']]);
        Library::ffi()->pqca_core_close($number);
    }

    public function testWrongKindAndInventedNumbers(): void
    {
        $core = new Core(self::CONFIG);
        $number = self::number($core);
        foreach (['engine', 'provisioning', 'erasure'] as $kind) {
            [$code, $error] = self::rawCall($kind, $number, 'operations');
            self::assertSame([1, 'invalid_handle'], [$code, $error['reason']], $kind);
            Library::ffi()->{"pqca_{$kind}_close"}($number);
        }
        self::assertSame(8, strlen($core->randomBytes(8)), "another kind's close closed it");
        foreach ([$number + 10_000, PHP_INT_MAX] as $invented) {
            [$code, $error] = self::rawCall('core', $invented, 'operations');
            self::assertSame([1, 'closed'], [$code, $error['reason']]);
        }
        [$code] = self::rawCall('core', 0, 'operations');
        self::assertSame(2, $code);
    }

    public function testStringsFreedTwiceOrForeignAreIgnored(): void
    {
        $core = new Core(self::CONFIG);
        $ffi = Library::ffi();
        $response = $ffi->new('char *');
        $error = $ffi->new('char *');
        $code = $ffi->pqca_core_call(self::number($core), 'operations', '{}', \FFI::addr($response), \FFI::addr($error));
        self::assertSame(Library::OK, $code);
        $ffi->pqca_string_free($response);
        $ffi->pqca_string_free($response);
        $mine = $ffi->new('char[11]', false);
        \FFI::memcpy($mine, "host-owned\0", 11);
        $ffi->pqca_string_free($ffi->cast('char *', \FFI::addr($mine)));
        self::assertSame('host-owned', \FFI::string($mine));
        \FFI::free($mine);
    }

    public function testAForkedChildIsRefusedAndTheParentKeepsItsHandle(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix are not available');
        }
        $core = new Core(self::CONFIG);
        $pid = pcntl_fork();
        if ($pid === 0) {
            $refused = false;
            try {
                $core->randomBytes(8);
            } catch (PqcaException $e) {
                $refused = $e->reason === 'forked';
            }
            unset($core); // the destructor closes it in the child: nothing of the parent's is released
            posix_kill(posix_getpid(), $refused ? SIGKILL : SIGTERM);
        }
        pcntl_waitpid($pid, $status);
        self::assertSame(SIGKILL, pcntl_wtermsig($status));
        self::assertSame(8, strlen($core->randomBytes(8)), "the child's close released the parent's handle");
    }
}
