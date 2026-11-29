<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;

/** Result of one wire call: success (status done|pending) or a catalogued failure with outcome/retryable. */
final readonly class WireResult
{
    /** @param list<array{pointer?: string, reason: string}> $details */
    private function __construct(
        public string $operationId,
        public ?int $httpStatus,
        public ?string $status,
        public ?int $revision,
        public mixed $data,
        public ?ErrorCode $error,
        public Outcome $outcome,
        public bool $retryable,
        public array $details,
        public bool $replayed,
        public ?int $retryAfterSeconds = null,
    ) {}

    public static function success(string $operationId, int $http, string $status, ?int $revision, mixed $data, bool $replayed): self
    {
        return new self($operationId, $http, $status, $revision, $data, null, $status === 'done' ? Outcome::Applied : Outcome::Unknown, false, [], $replayed);
    }

    /** @param list<array{pointer?: string, reason: string}> $details */
    public static function failure(
        string $operationId,
        ?int $http,
        ErrorCode $code,
        ?Outcome $outcome = null,
        ?bool $retryable = null,
        array $details = [],
        bool $replayed = false,
        ?int $retryAfterSeconds = null,
    ): self {
        return new self($operationId, $http, null, null, null, $code, $outcome ?? $code->defaultOutcome(), $retryable ?? $code->retryable(), $details, $replayed, $retryAfterSeconds);
    }

    public function ok(): bool
    {
        return $this->error === null;
    }

    public function pending(): bool
    {
        return $this->status === 'pending';
    }

    /** Consumer must reconcile through the owner's status operation with the same operation_id. */
    public function mustReconcile(): bool
    {
        return $this->outcome === Outcome::Unknown;
    }
}
