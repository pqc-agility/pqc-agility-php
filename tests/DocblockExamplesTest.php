<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\Engine;
use PqcAgility\Erasure;
use PqcAgility\Provisioning;

/**
 * The examples in the docblocks. Every example must parse, and every call on `$engine`,
 * `$provisioning`, `$erasure`, or `$core` must name an existing method with arguments its signature accepts,
 * so a renamed method or parameter fails here. Core examples need no database: they also run,
 * and each `var_dump(...); // expected` line must print what its comment says.
 */
final class DocblockExamplesTest extends TestCase
{
    private const RECEIVERS = [
        '$engine' => Engine::class,
        '$partnerEngine' => Engine::class,
        '$provisioning' => Provisioning::class,
        '$core' => Core::class,
        '$erasure' => Erasure::class,
    ];

    /** @return array<string, array{class-string, string}> */
    private static function examples(): array
    {
        $out = [];
        foreach ([Engine::class, Provisioning::class, Erasure::class, Core::class] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                $doc = $method->getDocComment();
                if ($doc === false || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $text = preg_replace('/^\s*\/?\*+\/?[ ]?/m', '', $doc) ?? '';
                if (preg_match_all('/```php\n(.*?)```/s', $text, $m)) {
                    foreach ($m[1] as $i => $code) {
                        $name = (new \ReflectionClass($class))->getShortName() . '::' . $method->getName();
                        $out[$name . ($i > 0 ? " #$i" : '')] = [$class, $code];
                    }
                }
            }
        }
        return $out;
    }

    public function testThereAreExamples(): void
    {
        $examples = self::examples();
        self::assertGreaterThanOrEqual(15, count($examples), implode(', ', array_keys($examples)));
        $core = array_filter($examples, fn ($e) => $e[0] === Core::class);
        self::assertGreaterThanOrEqual(4, count($core));
    }

    public function testCallsMatchTheApi(): void
    {
        foreach (self::examples() as $where => [, $code]) {
            $tokens = token_get_all("<?php\n" . $code, TOKEN_PARSE); // throws ParseError on bad syntax
            $tokens = array_values(array_filter(
                $tokens,
                fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            foreach ($tokens as $i => $t) {
                if (!is_array($t) || $t[0] !== T_VARIABLE || !isset(self::RECEIVERS[$t[1]])) {
                    continue;
                }
                $arrow = $tokens[$i + 1] ?? null;
                $name = $tokens[$i + 2] ?? null;
                if (!is_array($arrow) || $arrow[0] !== T_OBJECT_OPERATOR || !is_array($name)
                    || ($tokens[$i + 3] ?? null) !== '(') {
                    continue;
                }
                $class = self::RECEIVERS[$t[1]];
                self::assertTrue(method_exists($class, $name[1]), "$where: $class::{$name[1]} does not exist");
                self::checkArguments($where, new \ReflectionMethod($class, $name[1]), $tokens, $i + 4);
            }
        }
    }

    /** @param list<mixed> $tokens the call's arguments start at `$at` */
    private static function checkArguments(string $where, \ReflectionMethod $method, array $tokens, int $at): void
    {
        $positional = 0;
        $named = [];
        $depth = 0;
        $start = true;
        for ($k = $at; $k < count($tokens); $k++) {
            $t = $tokens[$k];
            if (in_array($t, ['(', '[', '{'], true) || (is_array($t) && $t[0] === T_CURLY_OPEN)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            if ($start && $t !== ')') {
                $isNamed = is_array($t) && $t[0] === T_STRING && ($tokens[$k + 1] ?? null) === ':';
                $isNamed ? $named[] = $t[1] : $positional++;
                $start = false;
            }
            if ($depth === 0 && $t === ',') {
                $start = true;
            }
        }
        $params = $method->getParameters();
        $label = "$where: {$method->class}::{$method->name}";
        self::assertLessThanOrEqual(count($params), $positional, "$label: too many arguments");
        $names = array_map(fn ($p) => $p->getName(), $params);
        foreach ($named as $n) {
            self::assertContains($n, $names, "$label: no parameter \$$n");
        }
        foreach ($params as $i => $p) {
            if (!$p->isOptional()) {
                self::assertTrue($i < $positional || in_array($p->getName(), $named, true), "$label: \${$p->getName()} missing");
            }
        }
    }

    public function testCoreExamplesRun(): void
    {
        foreach (self::examples() as $where => [$class, $code]) {
            if ($class !== Core::class) {
                continue;
            }
            preg_match_all('/var_dump\(.*\);\s*\/\/\s*(.+)$/m', $code, $m);
            $expected = array_map('trim', $m[1]);
            ob_start();
            try {
                eval("use PqcAgility\\Core;\nuse PqcAgility\\PqcaException;\n" . $code);
            } finally {
                $output = (string) ob_get_clean();
            }
            $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn ($l) => $l !== ''));
            self::assertSame($expected, $lines, $where);
        }
    }
}
