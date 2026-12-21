<?php

declare(strict_types=1);

namespace PqcAgility;

/** Who acts, for audit and approvals (canonical lowercase UUIDs). */
final readonly class Actor implements \JsonSerializable
{
    public function __construct(
        public string $actorId,
        public string $correlationId,
        public ?string $requestRef = null,
    ) {
    }

    /** @return array<string, string|null> */
    public function jsonSerialize(): array
    {
        return [
            'actor_id' => $this->actorId,
            'correlation_id' => $this->correlationId,
            'request_ref' => $this->requestRef,
        ];
    }
}
