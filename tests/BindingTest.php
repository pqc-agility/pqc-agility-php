<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\Engine;
use PqcAgility\Handle;
use PqcAgility\Library;

/** The declarations match the C header; versions, errors, and handle rules work. */
final class BindingTest extends TestCase
{
    use Support;

    private static function rust(): string
    {
        return getenv('PQCA_RUST_DIR') ?: dirname(__DIR__) . '/rust';
    }

    public function testDeclarationsMatchTheHeader(): void
    {
        $header = file_get_contents(self::rust() . '/crates/pqc-agility-ffi/include/pqc_agility.h');
        // Whole declarations, not only names: a changed parameter must fail here.
        $declarations = static function (string $text): array {
            $text = preg_replace(['~/\*.*?\*/~s', '~^\s*#.*$~m', '~\s+~'], ['', '', ' '], $text);
            preg_match_all('~[^;{}"]*\bpqca_[a-z_]+\s*\([^)]*\)~', $text, $m);
            $found = array_map(trim(...), $m[0]);
            sort($found);
            return $found;
        };
        self::assertSame($declarations($header), $declarations(Library::CDEF));
        // Typedefs too: the handle type is part of every declaration.
        $typedefs = static function (string $text): array {
            preg_match_all('~typedef [^;]*\bpqca_[a-z_]+\s*;~', $text, $m);
            $found = array_map(static fn (string $t): string => preg_replace('~\s+~', ' ', $t), $m[0]);
            sort($found);
            return $found;
        };
        self::assertSame($typedefs($header), $typedefs(Library::CDEF));
    }

    public function testEveryMethodNamesAnOperationOfTheLibrary(): void
    {
        // Each method's ->call('name', ...) must be an operation the library lists for that handle
        // (read from the Rust core, which refuses any other name).
        $lists = file_get_contents(self::rust() . '/crates/pqc-agility-ffi/src/lib.rs');
        foreach (glob(__DIR__ . '/../src/*.php') as $file) {
            $class = 'PqcAgility\\' . basename($file, '.php');
            if (!is_subclass_of($class, Handle::class)) {
                continue;
            }
            $kind = strtoupper((new \ReflectionClassConstant($class, 'KIND'))->getValue());
            self::assertSame(1, preg_match("~pub const {$kind}: &\\[&str\\] = &\\[(.*?)\\];~s", $lists, $block), $kind);
            preg_match_all('~"([a-z_]+)"~', $block[1], $listed);
            preg_match_all("~->call\\(\\s*'([a-z_]+)'~", file_get_contents($file), $used);
            self::assertNotEmpty($used[1], $class);
            self::assertSame([], array_values(array_diff($used[1], $listed[1])), $class);
        }
    }

    public function testOperationsAreReportedAndOthersRefused(): void
    {
        $core = new Core(['config_version' => 1, 'profile' => 'development']);
        $r = $core->call('operations');
        self::assertContains('protect_field', $r['operations']);
        self::assertMatchesRegularExpression('/^\d+\.\d+$/', $r['abi']);
        $e = $this->assertReason('unsupported', fn () => $core->call('not_an_operation'));
        self::assertStringContainsString('not_an_operation', $e->detail);
        // Text that does not look like an operation name (a key put in the wrong place) is not echoed.
        $e = $this->assertReason('unsupported', fn () => $core->call('00112233445566778899aabbccddeeff'));
        self::assertStringNotContainsString('00112233', $e->detail);
    }

    public function testEveryHandleInTheHeaderHasAClass(): void
    {
        // A handle the core adds (typedef uint64_t pqca_x) must get a class here too.
        $header = file_get_contents(self::rust() . '/crates/pqc-agility-ffi/include/pqc_agility.h');
        preg_match_all('~typedef uint64_t pqca_([a-z_]+);~', $header, $m);
        $handles = $m[1];
        sort($handles);
        $kinds = [];
        foreach (glob(__DIR__ . '/../src/*.php') as $file) {
            $class = 'PqcAgility\\' . basename($file, '.php');
            if (is_subclass_of($class, Handle::class)) {
                $kinds[] = (new \ReflectionClassConstant($class, 'KIND'))->getValue();
            }
        }
        sort($kinds);
        self::assertNotEmpty($handles);
        self::assertSame($handles, $kinds);
    }

    public function testVersion(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', Library::version());
    }

    public function testConfigurationErrors(): void
    {
        $this->assertReason('invalid_config', fn () => new Engine(['service_name' => 'x']));
        $e = $this->assertReason('invalid_config', fn () => new Engine(
            self::config('PQCA_UNSET', service_name: 'x', profile: 'production'),
        ));
        self::assertStringContainsString('development', $e->detail);
    }

    public function testSpecDeploymentExamples(): void
    {
        $files = glob(self::rust() . '/spec/interfaces/examples/deployment/invalid/*.json');
        self::assertGreaterThanOrEqual(4, count($files));
        foreach ($files as $file) {
            $config = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertReason('invalid_config', fn () => new Engine($config));
        }
    }

    public function testHandlesCloseAndCannotBeSerialized(): void
    {
        $core = new Core(['config_version' => 1, 'profile' => 'development']);
        self::assertSame(16, strlen($core->randomBytes(16)));
        self::assertSame(['state' => 'open'], $core->__debugInfo());
        $core->close();
        $core->close();
        $this->assertReason('closed', fn () => $core->randomBytes(16));
        $this->expectException(\LogicException::class);
        serialize($core);
    }

    public function testRequestsThatAreNotTextAreRefusedWithoutTheirContent(): void
    {
        $core = new Core(['config_version' => 1, 'profile' => 'development']);
        $this->assertReason('invalid_request', fn () => $core->call("digest\0", []));
        $e = $this->assertReason('invalid_request', fn () => $core->call('digest', ['algorithm' => "secret\xff"]));
        self::assertStringNotContainsString('secret', $e->getMessage());
        self::assertNull($e->getPrevious());
        $this->assertReason('unsupported', fn () => $core->call('no_such_operation'));
        // JSON has no NaN or infinity.
        foreach ([INF, -INF, NAN] as $n) {
            $e = $this->assertReason('invalid_request', fn () => $core->call('random_bytes', ['length' => $n]));
            self::assertStringContainsString('NaN or infinite', $e->getMessage());
        }
        // Text inside a request is escaped, so a NUL there reaches the library intact.
        self::assertSame(32, strlen($core->digest('SHA-256', "a\0b")));
    }

    public function testSecretsStayOutOfStackTraces(): void
    {
        $core = new Core(['config_version' => 1, 'profile' => 'development']);
        $e = $this->assertReason('algorithm_not_served', fn () => $core->sign('Ed25519', 'the-private-key', 'the-message'));
        // Only this library's frames: the closure above is the test's own.
        $frames = array_filter($e->getTrace(), static fn (array $f): bool => str_starts_with($f['class'] ?? '', 'PqcAgility\\')
            && !str_contains($f['class'], '\\Tests\\'));
        self::assertNotEmpty($frames);
        $sensitive = 0;
        array_walk_recursive($frames, static function (mixed $v) use (&$sensitive): void {
            if (is_string($v)) {
                self::assertStringNotContainsString('the-private-key', $v);
                self::assertStringNotContainsString(base64_encode('the-private-key'), $v);
            }
            $sensitive += $v instanceof \SensitiveParameterValue ? 1 : 0;
        });
        self::assertGreaterThanOrEqual(ini_get('zend.exception_ignore_args') ? 0 : 3, $sensitive);
    }
}
