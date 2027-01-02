<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\PqcaException;

/**
 * The backend settings: the same rules and messages in every language (the spec's
 * conformance/vectors/backend-map-v1.json). PHP has no native backend, so every algorithm the
 * core serves runs in the core, and a configuration asking for native is refused.
 */
final class BackendsTest extends TestCase
{
    private const BASE = ['config_version' => 1, 'profile' => 'development', 'io' => 'native'];
    private const THROUGH_C_ABI = 'the language package runs every algorithm in the core';

    public function testTheRegistryIsTheSpecRegistry(): void
    {
        $rust = getenv('PQCA_RUST_DIR') ?: dirname(__DIR__) . '/rust';
        $vectors = json_decode(
            (string) file_get_contents($rust . '/spec/conformance/vectors/backend-map-v1.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame($vectors['registry'], Core::ALGORITHMS);
    }

    public function testEveryServedAlgorithmRunsInTheCore(): void
    {
        $core = new Core(self::BASE);
        $providers = $core->providers();
        $backends = $core->backends();
        self::assertSame(Core::ALGORITHMS, array_keys($backends));
        self::assertSame('core', $backends['ML-DSA-65']);
        self::assertNotSame('', $providers['ML-DSA-65']);
        foreach ($backends as $algorithm => $backend) {
            self::assertSame($backend === 'core', array_key_exists($algorithm, $providers), $algorithm);
        }
    }

    public function testTheCoreSettingsAreAccepted(): void
    {
        foreach ([
            ['backend' => 'core'],
            ['backend' => 'auto', 'provider_order' => ['core', 'native']],
            ['algorithm_backends' => ['ML-DSA-65' => 'core']],
        ] as $crypto) {
            self::assertSame('core', (new Core(self::BASE + ['crypto' => $crypto]))->backends()['ML-DSA-65']);
        }
    }

    public function testNativeSettingsAreRefusedWithTheSharedMessages(): void
    {
        foreach ([
            [['backend' => 'native'], 'crypto.backend native: ' . self::THROUGH_C_ABI],
            [['backend' => 'auto', 'provider_order' => ['native']], 'crypto.provider_order without core: ' . self::THROUGH_C_ABI],
            [['algorithm_backends' => ['ML-DSA-65' => 'native']],
             'crypto.algorithm_backends: ML-DSA-65 is pinned to native, which cannot serve it: ' . self::THROUGH_C_ABI],
            [['backend' => 'fast'], 'crypto.backend must be core, native, or auto'],
            [['algorithm_backends' => ['MD5' => 'core']], 'crypto.algorithm_backends: MD5 is not in the algorithm registry'],
        ] as [$crypto, $needle]) {
            try {
                new Core(self::BASE + ['crypto' => $crypto]);
                self::fail('accepted ' . json_encode($crypto));
            } catch (PqcaException $e) {
                self::assertSame('invalid_config', $e->reason);
                self::assertStringContainsString($needle, $e->detail);
            }
        }
    }
}
