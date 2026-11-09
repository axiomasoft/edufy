<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\School;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\School\ClubLeadership;
use Messenger\Application\Ports\School\ClubMembershipReader;
use Throwable;

/**
 * School club leadership/membership facts for the messenger gate over school.club_*. Clubs are school rows, so
 * every call is school-scoped (the current tenant, or the school asked about). No school or any wire failure throws
 * CapabilityUnavailable: the gate denies, it never guesses.
 */
final readonly class HttpClubReaders implements ClubLeadership, ClubMembershipReader
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context, private TenantContext $tenant) {}

    public function canLead(string $userId, string $clubId): bool
    {
        return $this->ask('can_lead', 'club_leadership.can_lead', $this->school(), ['actor_id' => $userId, 'club_id' => $clubId]);
    }

    public function isActiveMember(string $studentId, string $clubId): bool
    {
        return $this->ask('active_member', 'club_membership_reader.is_active_member', $this->school(), ['actor_id' => $studentId, 'club_id' => $clubId]);
    }

    public function belongsToSchool(string $clubId, string $schoolId): bool
    {
        // This port asks only about the club's school and has no actor. The nil UUID supplies the required
        // actor without inventing a user; the actor-dependent facts in the reply are deliberately ignored.
        return $this->ask('belongs_to_school', 'club_membership_reader.belongs_to_school', $schoolId, [
            'actor_id' => '00000000-0000-0000-0000-000000000000', 'club_id' => $clubId, 'school_id' => $schoolId,
        ]);
    }

    /** @param array<string, string> $payload */
    private function ask(string $field, string $purpose, string $school, array $payload): bool
    {
        $result = $this->client->call('school.club_membership.read', $payload, ($this->context)($purpose, $school));
        $facts = $result->ok() && ! $result->pending() ? ($result->data['result'] ?? null) : null;
        $answer = is_array($facts) ? ($facts[$field] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('community.school.'.$purpose, 'school', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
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
            throw new CapabilityUnavailable('community.school.club_reader.school_scope', 'school', 'school_scope_required');
        }

        return $school;
    }
}
