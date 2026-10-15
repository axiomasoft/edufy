<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Academy;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\Academy\ClubLeadership;
use Messenger\Application\Ports\Academy\ClubMembershipReader;
use Throwable;

/**
 * C3.1: academy club leadership/membership facts for the messenger gate over academy.club_*. Clubs are school rows, so
 * every call is school-scoped (the current tenant, or the school asked about). No school or any wire failure throws
 * CapabilityUnavailable: the gate denies, it never guesses.
 */
final readonly class HttpClubReaders implements ClubLeadership, ClubMembershipReader
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context, private TenantContext $tenant) {}

    public function canLead(string $userId, string $clubId): bool
    {
        return $this->ask('academy.club_leadership.can_lead', 'club_leadership.can_lead', $this->school(), ['user_id' => $userId, 'club_id' => $clubId]);
    }

    public function isActiveMember(string $studentId, string $clubId): bool
    {
        return $this->ask('academy.club_membership_reader.is_active_member', 'club_membership_reader.is_active_member', $this->school(), ['student_id' => $studentId, 'club_id' => $clubId]);
    }

    public function belongsToSchool(string $clubId, string $schoolId): bool
    {
        return $this->ask('academy.club_membership_reader.belongs_to_school', 'club_membership_reader.belongs_to_school', $schoolId, ['club_id' => $clubId, 'school_id' => $schoolId]);
    }

    /** @param array<string, string> $payload */
    private function ask(string $operation, string $purpose, string $school, array $payload): bool
    {
        $result = $this->client->call($operation, $payload, ($this->context)($purpose, $school));
        $answer = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('community.academy.'.$purpose, 'academy', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }

    private function school(): string
    {
        try {
            $school = $this->tenant->key()->storedId();
        } catch (Throwable) {
            $school = null;
        }
        if (! is_string($school) || $school === '') {
            throw new CapabilityUnavailable('community.academy.club_reader.school_scope', 'academy', 'school_scope_required');
        }

        return $school;
    }
}
