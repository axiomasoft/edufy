<?php

declare(strict_types=1);

namespace Edufy\Wire;

/** Wire error catalogue (contracts/_shared/errors.json, contracts/README.md). Client-only codes never come from an owner. */
enum ErrorCode: string
{
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case StaleRevision = 'stale_revision';
    case IdempotencyConflict = 'idempotency_conflict';
    case CommandInProgress = 'command_in_progress';
    case Invalid = 'invalid';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';
    case NotImplemented = 'not_implemented';
    case Timeout = 'timeout';
    case ContractViolation = 'contract_violation';

    public function http(): ?int
    {
        return match ($this) {
            self::Unauthenticated => 401,
            self::Forbidden => 403,
            self::NotFound => 404,
            self::Conflict, self::StaleRevision, self::IdempotencyConflict, self::CommandInProgress => 409,
            self::Invalid => 422,
            self::RateLimited => 429,
            self::Unavailable => 503,
            self::NotImplemented => 501,
            self::Timeout, self::ContractViolation => null,
        };
    }

    public function retryable(): bool
    {
        return in_array($this, [self::CommandInProgress, self::RateLimited, self::Unavailable, self::Timeout], true);
    }

    public function defaultOutcome(): Outcome
    {
        return in_array($this, [self::CommandInProgress, self::Timeout, self::ContractViolation], true) ? Outcome::Unknown : Outcome::NotApplied;
    }

    public function clientOnly(): bool
    {
        return $this->http() === null;
    }

    public static function forHttpStatus(int $status): self
    {
        return match (true) {
            $status === 401 => self::Unauthenticated,
            $status === 403 => self::Forbidden,
            $status === 404 => self::NotFound,
            $status === 409 => self::Conflict,
            $status === 422, $status === 400 => self::Invalid,
            $status === 429 => self::RateLimited,
            $status === 501 => self::NotImplemented,
            default => self::Unavailable,
        };
    }
}
