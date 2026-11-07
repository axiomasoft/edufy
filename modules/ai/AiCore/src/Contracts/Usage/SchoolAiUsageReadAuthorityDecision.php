<?php

declare(strict_types=1);

namespace AiCore\Contracts\Usage;

/**
 * Stub decision value object for external azguard school AI usage read authority (I22 M4).
 *
 * @param  list<string>  $allowedDimensions
 * @param  array<string, mixed>  $metadata
 */
final readonly class SchoolAiUsageReadAuthorityDecision
{
    /**
     * @param  list<string>  $allowedDimensions
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public ?string $actorId = null,
        public ?string $schoolId = null,
        public array $allowedDimensions = ['school', 'agent_code', 'model'],
        public bool $allowPersonDimensions = false,
        public array $metadata = [],
    ) {}

    /**
     * @param  list<string>  $allowedDimensions
     * @param  array<string, mixed>  $metadata
     */
    public static function allow(
        string $actorId,
        string $schoolId,
        array $allowedDimensions = ['school', 'agent_code', 'model'],
        bool $allowPersonDimensions = false,
        string $reason = 'azguard.authorized',
        array $metadata = [],
    ): self {
        return new self(
            allowed: true,
            reason: $reason,
            actorId: $actorId,
            schoolId: $schoolId,
            allowedDimensions: $allowedDimensions,
            allowPersonDimensions: $allowPersonDimensions,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function deny(string $reason, array $metadata = []): self
    {
        return new self(
            allowed: false,
            reason: $reason,
            actorId: null,
            schoolId: null,
            allowedDimensions: [],
            allowPersonDimensions: false,
            metadata: $metadata,
        );
    }
}
