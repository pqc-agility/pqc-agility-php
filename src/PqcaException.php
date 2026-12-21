<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * A failed call. `reason` is a stable code (for example `key_not_found` or `invalid_request`).
 * The message never contains plaintext or key material.
 */
final class PqcaException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $detail,
        public readonly ?string $correlationId = null,
    ) {
        parent::__construct("{$reason}: {$detail}");
    }
}
