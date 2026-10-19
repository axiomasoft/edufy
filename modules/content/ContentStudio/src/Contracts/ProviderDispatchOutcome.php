<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class ProviderDispatchOutcome
{
    private function __construct(
        public bool $dispatched,
        public ?ProviderDispatchJobRef $job,
        public ?ProviderDispatchDenyReason $denyReason,
        public ?string $message,
    ) {}

    public static function dispatched(ProviderDispatchJobRef $job): self
    {
        return new self(dispatched: true, job: $job, denyReason: null, message: null);
    }

    public static function denied(ProviderDispatchDenyReason $reason, string $message): self
    {
        return new self(dispatched: false, job: null, denyReason: $reason, message: $message);
    }

    public static function failed(string $message): self
    {
        return new self(dispatched: false, job: null, denyReason: null, message: $message);
    }

    public function accepted(): bool
    {
        return $this->dispatched && $this->job !== null;
    }
}
