<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * Which backend and provider run each algorithm, shared by the engine and core handles. PHP runs
 * every algorithm in the Rust core; the core checks the settings `crypto.backend`,
 * `crypto.provider_order` and `crypto.algorithm_backends` with the same rules and messages as in
 * the other languages, and refuses a setting asking for a native backend when the handle opens.
 *
 * @internal
 */
trait Backends
{
    /** The algorithm registry, in its order (the spec's backend-map-v1 vectors carry it too). */
    public const ALGORITHMS = [
        'AES-256-CTR', 'XCHACHA20', 'ML-KEM-768', 'ML-KEM-1024', 'X25519', 'X25519MLKEM768',
        'X-WING', 'HQC-KEM', 'ML-DSA-65', 'ML-DSA-87', 'SLH-DSA-SHA2-128s', 'SLH-DSA-SHA2-192s',
        'SLH-DSA-SHA2-256s', 'Ed25519', 'Ed448', 'ECDSA-P384', 'RSA-4096',
        'MLDSA65-Ed25519-SHA512', 'MLDSA87-ECDSA-P384-SHA512', 'MLDSA87-Ed448-SHAKE256',
        'HMAC-SHA256', 'HMAC-SHA384', 'HMAC-SHA512', 'KMAC256', 'HKDF-SHA-256', 'AES-256-KW',
        'SHA-512', 'SHA-384', 'SHA-256',
    ];

    /**
     * The provider running each algorithm the Rust core serves, for example
     * `['ML-DSA-65' => 'aws-lc-rs', 'KMAC256' => 'rustcrypto', ...]`.
     *
     * @return array<string, string>
     */
    public function providers(): array
    {
        /** @var array<string, string> */
        return $this->call('providers')['providers'];
    }

    /**
     * Which backend runs each algorithm of the registry: `core`, or `none` where the core does
     * not serve it (the policy or the providers leave it out). PHP has no native backend.
     *
     * @return array<string, 'core'|'none'>
     */
    public function backends(): array
    {
        $served = $this->providers();
        $out = [];
        foreach (self::ALGORITHMS as $algorithm) {
            $out[$algorithm] = array_key_exists($algorithm, $served) ? 'core' : 'none';
        }
        return $out;
    }
}
