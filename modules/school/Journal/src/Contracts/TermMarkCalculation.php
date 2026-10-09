<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class TermMarkCalculation
{
    public function __construct(
        public ?string $value,
        public ?string $numericValue,
        public bool $requiresManualInput = false,
        public ?string $reason = null,
    ) {}

    public static function noData(): self
    {
        return new self(value: 'н/а', numericValue: null);
    }

    public static function blocked(string $reason): self
    {
        return new self(value: null, numericValue: null, requiresManualInput: true, reason: $reason);
    }
}
