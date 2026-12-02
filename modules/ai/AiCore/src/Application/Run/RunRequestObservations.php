<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\WireException;

final class RunRequestObservations
{
    public const int SENSITIVE_BUDGET_MS = 8000;

    public const int READ_STEP_BUDGET_MS = 2000;

    public const int RESERVE_MIN_REMAINING_MS = 1500;

    private static ?self $active = null;

    private array $entitlements = [];

    private array $consents = [];

    private array $erasures = [];

    private array $memberships = [];

    private int $downstreamCalls = 0;

    private readonly ?Deadline $deadline;

    public function __construct(?Deadline $deadline = null)
    {
        $this->deadline = $deadline ?? self::requestDeadline();
    }

    public static function requestDeadline(): ?Deadline
    {
        if (app()->bound(Deadline::class)) {
            return app(Deadline::class);
        }

        return request()->attributes->get('edufy.deadline');
    }

    public function deadline(): ?Deadline
    {
        return $this->deadline;
    }

    public function remainingMs(): ?int
    {
        return $this->deadline?->remainingMs();
    }

    public static function current(): ?self
    {
        return self::$active;
    }

    public static function runWith(self $observations, callable $callback): mixed
    {
        $previous = self::$active;
        self::$active = $observations;
        try {
            return $callback();
        } finally {
            self::$active = $previous;
        }
    }

    public function requireBudget(int $minRequiredMs, string $stage): void
    {
        if ($this->deadline !== null && ($this->deadline->remainingMs() < $minRequiredMs
            || $this->deadline->outboundBudgetMs($minRequiredMs) === null)) {
            throw new WireException(ErrorCode::Unavailable, [
                ['reason' => 'wire.deadline_exceeded'], ['reason' => $stage],
            ], Outcome::NotApplied);
        }
    }

    private function remember(array &$entries, string $key, string $stage, callable $loader): mixed
    {
        if (! array_key_exists($key, $entries)) {
            $this->requireBudget(Deadline::MIN_CALL_BUDGET_MS, $stage);
            $this->downstreamCalls++;
            $entries[$key] = $loader();
        }

        return $entries[$key];
    }

    public function rememberEntitlement(string $schoolId, string $agentCode, callable $loader): bool
    {
        return $this->remember($this->entitlements, $schoolId."\0".$agentCode, 'commerce.entitlement', $loader);
    }

    public function rememberConsent(string $schoolId, string $studentId, string $type, callable $loader): mixed
    {
        return $this->remember($this->consents, $schoolId."\0".$studentId."\0".$type, 'identity.consent', $loader);
    }

    public function rememberErasures(string $scopeKey, string $studentId, callable $loader): array
    {
        $stage = str_starts_with($scopeKey, 'school:') ? 'platform.erasure.school' : 'platform.erasure.platform';

        return $this->remember($this->erasures, $scopeKey."\0".$studentId, $stage, $loader);
    }

    public function rememberMembership(string $schoolId, string $actorId, callable $loader): mixed
    {
        return $this->remember($this->memberships, $schoolId."\0".$actorId, 'school.membership', $loader);
    }

    public function downstreamCallCount(): int
    {
        return $this->downstreamCalls;
    }
}
