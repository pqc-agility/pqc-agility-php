<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PqcAgility\Actor;
use PqcAgility\PqcaException;

trait Support
{
    private const ACTOR_ID = '0190f1a2-0000-7000-8000-000000000001';

    private static function uuid7(): string
    {
        $h = str_pad(dechex((int) (microtime(true) * 1000)), 12, '0', STR_PAD_LEFT) . bin2hex(random_bytes(10));
        $h[12] = '7';
        $h[16] = '89ab'[hexdec($h[16]) & 3];
        return vsprintf('%s-%s-%s-%s-%s', [
            substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20),
        ]);
    }

    private static function actor(): Actor
    {
        return new Actor(self::uuid7(), self::uuid7(), 'PHP-1');
    }

    private function assertReason(string $reason, callable $call): PqcaException
    {
        try {
            $call();
        } catch (PqcaException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
            return $e;
        }
        self::fail("expected {$reason}");
    }

    private static function roleEnv(string $prefix, string $user, string $password): void
    {
        $env = [
            'HOST' => getenv('PQCA_TEST_PG_HOST'), 'PORT' => getenv('PQCA_TEST_PG_PORT'), 'DATABASE' => 'pqca',
            'USER' => $user, 'PASSWORD' => $password, 'ACTOR_ID' => self::ACTOR_ID,
            'APP_SCHEMA' => 'app_service_example', 'REQUIRE_TLS' => 'false',
        ];
        $ca = getenv('PQCA_TEST_PG_CA_FILE');
        if (is_string($ca) && $ca !== '') {
            $env = ['REQUIRE_TLS' => 'true', 'CA_FILE' => $ca] + $env;
        }
        foreach ($env as $name => $value) {
            putenv("{$prefix}_{$name}={$value}");
        }
    }

    /** @return array<string, mixed> */
    private static function config(string $prefix, mixed ...$extra): array
    {
        return $extra + [
            'config_version' => 1,
            'profile' => 'development',
            'crypto' => ['backend' => 'auto', 'core_providers' => ['aws-lc', 'rustcrypto']],
            'io' => 'rust',
            'database' => ['kind' => 'postgresql', 'env_prefix' => $prefix],
            'secrets' => ['kind' => 'dev_database', 'schema' => 'security_keys_dev'],
        ];
    }

    private static function requireDatabase(): void
    {
        if (!getenv('PQCA_TEST_PG_HOST') || !getenv('PQCA_TEST_PG_PORT')) {
            self::markTestSkipped('PQCA_TEST_PG_HOST / PQCA_TEST_PG_PORT not set');
        }
    }
}
