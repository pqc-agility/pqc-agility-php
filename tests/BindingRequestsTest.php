<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\Handle;
use PqcAgility\Library;
use PqcAgility\PqcaException;

/**
 * The adapter's own refusals (interface contracts, Section 4.6), case by case from the spec's
 * binding-requests-v1 suite: every case is mapped to PHP values here, or named as one PHP cannot
 * express.
 */
final class BindingRequestsTest extends TestCase
{
    private const CONFIG = ['config_version' => 1, 'profile' => 'development'];

    /**
     * PHP cannot build these: integers are 64-bit and floats are doubles (10^400 is INF, its own
     * case); and PHP itself turns numeric text keys into integers, which JSON writes back as text.
     */
    private const NOT_EXPRESSIBLE = ['number_beyond_double', 'key_not_text'];

    /** @return array<string, mixed> */
    private static function suite(): array
    {
        $rust = getenv('PQCA_RUST_DIR') ?: dirname(__DIR__) . '/rust';
        $text = file_get_contents($rust . '/spec/conformance/bindings/binding-requests-v1.json');
        return json_decode($text, true, 16, JSON_THROW_ON_ERROR);
    }

    private static function nested(int $levels): array
    {
        $v = [];
        for ($i = 1; $i < $levels; $i++) {
            $v = [$v];
        }
        return $v;
    }

    /** @return array<string, \Closure(Core): mixed> */
    private static function cases(): array
    {
        return [
            'closed_handle' => static function (): mixed {
                $core = new Core(self::CONFIG);
                $core->close();
                return $core->call('random_bytes', ['length' => 4]);
            },
            'unknown_operation' => static fn (Core $c) => $c->call('not_an_operation'),
            'unknown_operation_not_name_like' => static fn (Core $c) => $c->call('PQCA-CANARY-1'),
            'operation_with_nul' => static fn (Core $c) => $c->call("random_bytes\0x", ['length' => 4]),
            'number_nan' => static fn (Core $c) => $c->call('random_bytes', ['length' => NAN]),
            'number_positive_infinity' => static fn (Core $c) => $c->call('random_bytes', ['length' => INF]),
            'number_negative_infinity' => static fn (Core $c) => $c->call('random_bytes', ['length' => -INF]),
            'text_not_unicode' => static fn (Core $c) => $c->call('digest', ['algorithm' => "\xff", 'data_b64' => '']),
            'type_without_json_form' => static fn (Core $c) => $c->call('random_bytes', ['length' => static fn () => 4]),
            'nested_128' => static fn (Core $c) => $c->call('random_bytes', ['length' => 4, 'x' => self::nested(127)]),
            'nested_127' => static fn (Core $c) => $c->call('random_bytes', ['length' => 4, 'x' => self::nested(126)]),
            // The C-string conversion itself, past the operation list (as with a library that has none).
            'nul_in_c_string' => static fn (Core $c) => \Closure::bind(
                function (): array {
                    return $this->raw("random_bytes\0x", ['length' => 4]);
                },
                $c,
                Handle::class,
            )(),
            'nul_inside_request_text' => static fn (Core $c) => $c->digest('SHA-256', "a\0b"),
        ];
    }

    public function testEveryCaseIsMappedOrNamed(): void
    {
        foreach (self::suite()['cases'] as $c) {
            self::assertTrue(array_key_exists($c['id'], self::cases()) || in_array($c['id'], self::NOT_EXPRESSIBLE, true), $c['id']);
        }
    }

    public function testCases(): void
    {
        $suite = self::suite();
        $boundary = array_filter($suite['messages'], static fn (string $m): bool => !str_contains($m, '<'));
        $cases = self::cases();
        foreach ($suite['cases'] as $c) {
            if (!array_key_exists($c['id'], $cases)) {
                continue;
            }
            $core = new Core(self::CONFIG);
            try {
                $result = $cases[$c['id']]($core);
                self::assertFalse($c['boundary'] ?? true, "{$c['id']}: no refusal");
                if ($c['id'] === 'nul_inside_request_text') {
                    self::assertSame(32, strlen($result));
                }
            } catch (PqcaException $e) {
                if (($c['boundary'] ?? true) === false) {
                    self::assertNotContains($e->detail, $boundary, "{$c['id']}: answered by the adapter");
                    continue;
                }
                self::assertSame($c['reason'], $e->reason, $c['id']);
                self::assertSame(str_replace('<version>', Library::version(), $c['message']), $e->detail, $c['id']);
            } finally {
                $core->close();
            }
        }
    }
}
