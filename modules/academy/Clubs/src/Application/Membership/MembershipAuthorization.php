<?php

declare(strict_types=1);

namespace Clubs\Application\Membership;

use Closure;
use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Contracts\ClubMembershipObservation;
use Clubs\Domain\Fsm\Guards\ClubMembershipGuard;
use Clubs\Domain\Fsm\Policies\ClubMembershipPolicy;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One writer call, one current owner observation. No facts supplied in an FSM payload grant authority.
 * Identity's existing current-read semantics are retained; this is not a distributed lease or revision.
 */
final class MembershipAuthorization implements ClubMembershipObservation
{
    private bool $running = false;

    /** @var array<string, mixed>|null */
    private ?array $current = null;

    public function __construct(
        private readonly ParentRelationshipReader|Closure|null $parents = null,
    ) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(string $edge, ?string $membershipId, ?string $actorId, array $payload, Closure $operation): mixed
    {
        if (DB::connection()->transactionLevel() !== 0 || $this->running) {
            throw new LogicException('Club membership owner reads require no caller transaction or nested membership operation.');
        }

        $this->running = true;
        try {
            $tenant = app(TenantContext::class)->key();
            $member = $membershipId === null ? null : ClubMember::query()->findOrFail($membershipId);
            $clubId = $member?->club_id ?? ($payload['club_id'] ?? null);
            $club = Club::query()->findOrFail($clubId);
            $subject = $member === null ? [] : ModelSnapshot::encode($member);
            $clubFacts = ModelSnapshot::encode($club);
            // Capture local permission bindings before invoking the collaborator. Its answer must not outlive
            // a changed staff/verification pointer, even when the current implementation is a local reader.
            $leaderEdge = in_array($edge, ['club.activate', 'club.reject', 'club.remove'], true);
            $leadership = $leaderEdge ? $this->leadershipBindings($club->id, $actorId) : [];
            [$guard, $policy] = $this->observe($edge, $actorId, $subject, $payload, $club);

            return DB::transaction(function () use ($edge, $membershipId, $actorId, $payload, $operation, $tenant, $subject, $clubFacts, $leaderEdge, $leadership, $guard, $policy): mixed {
                if ($tenant != app(TenantContext::class)->key()) {
                    throw new LogicException('Club membership tenant changed after owner observation.');
                }
                // All interactive membership writes lock the club first, then the member. Process closure
                // has no owner IO and retains its existing delivery transaction and member-only lock.
                $club = Club::query()->lockForUpdate()->find($clubFacts['id']);
                if ($club === null) {
                    throw new LogicException('Club binding changed after owner observation.');
                }
                $member = $membershipId === null ? null : ClubMember::query()->lockForUpdate()->find($membershipId);
                if ($membershipId !== null && $member === null) {
                    throw new LogicException('Membership binding changed after owner observation.');
                }
                $currentTenant = app(TenantContext::class)->key();
                if ($tenant != $currentTenant || ModelSnapshot::encode($club) !== $clubFacts
                    || ($member === null ? [] : ModelSnapshot::encode($member)) !== $subject
                    || ($member !== null && $member->school_id !== $club->school_id)
                    || ($leaderEdge && $this->leadershipBindings($club->id, $actorId, lock: true) !== $leadership)) {
                    throw new LogicException('Club membership bindings changed after owner observation.');
                }
                $this->current = compact('edge', 'actorId', 'payload', 'subject', 'guard', 'policy', 'tenant');
                try {
                    return $operation();
                } finally {
                    $this->current = null;
                }
            });
        } finally {
            $this->running = false;
        }
    }

    public function prepared(): bool
    {
        return $this->current !== null;
    }

    public function guard(string $edge, array $subject, array $payload): bool
    {
        return $this->matches($edge, $subject, $payload) && $this->current['guard'] === true;
    }

    public function policy(string $edge, ?string $actorId, array $subject, array $payload): bool
    {
        return $this->matches($edge, $subject, $payload) && $this->current['actorId'] === $actorId && $this->current['policy'] === true;
    }

    /** @param array<string, mixed> $subject
     * @param  array<string, mixed>  $payload
     * @return array{bool, bool}
     */
    private function observe(string $edge, ?string $actorId, array $subject, array $payload, Club $club): array
    {
        if ($edge === 'club.request') {
            if (! $club->is_active) {
                return [false, false];
            }
            $studentId = $payload['student_id'];
        } else {
            $studentId = $subject['student_id'];
            $from = match ($edge) {
                'club.activate', 'club.reject', 'club.withdraw', 'club.parent_approve' => ['pending'],
                'club.leave' => ['active'],
                'club.remove' => ['pending', 'active'],
                default => throw new LogicException('Unsupported observed membership edge.'),
            };
            if (! in_array($subject['status'], $from, true)) {
                return [false, false];
            }
        }

        $policy = app(ClubMembershipPolicy::class);
        if ($edge === 'club.request') {
            return [true, $policy->request($actorId, $payload)];
        }
        if ($edge === 'club.parent_approve') {
            ServiceCatalog::requireCapability('academy.membership.parent_relationship', 'academy');

            return [true, in_array($studentId, $this->parents()->childrenAmong($actorId, [$studentId]), true)];
        }
        if (in_array($edge, ['club.withdraw', 'club.leave'], true)) {
            return [true, $policy->applicant($actorId, $subject, $payload, $edge)];
        }
        if ($edge === 'club.activate' && ! app(ClubMembershipGuard::class)->activate($subject, $payload)) {
            return [false, false];
        }

        return [true, $policy->leader($actorId, $subject, $payload, $edge)];
    }

    /** @return array<string, array<string, mixed>> */
    private function leadershipBindings(string $clubId, ?string $actorId, bool $lock = false): array
    {
        $query = ClubStaff::query()->where('club_id', $clubId)->where('user_id', $actorId)->orderBy('id');
        $staff = $query->get();
        $verifications = ClubStaffVerification::query()->whereIn('id', $staff->pluck('verification_id')->filter()->all())->orderBy('id');
        $verifications = ($lock ? $verifications->lockForUpdate() : $verifications)->get();
        // Vetting takes the verification before updating its staff pointer; keep the same lock order.
        $staff = $lock ? $query->lockForUpdate()->get() : $staff;
        $bindings = [];
        foreach ($staff as $row) {
            $bindings['staff:'.$row->id] = ModelSnapshot::encode($row);
        }
        foreach ($verifications as $row) {
            $bindings['verification:'.$row->id] = ModelSnapshot::encode($row);
        }

        return $bindings;
    }

    /** @param array<string, mixed> $subject
     * @param  array<string, mixed>  $payload
     */
    private function matches(string $edge, array $subject, array $payload): bool
    {
        return $this->current !== null && $this->current['edge'] === $edge
            && $this->current['subject'] === $subject && $this->current['payload'] === $payload
            && $this->current['tenant'] == app(TenantContext::class)->key();
    }

    private function parents(): ParentRelationshipReader
    {
        return $this->resolve($this->parents, ParentRelationshipReader::class);
    }

    private function resolve(?object $dependency, string $contract): object
    {
        $resolved = $dependency instanceof Closure ? $dependency() : ($dependency ?? app($contract));
        if (! $resolved instanceof $contract) {
            throw new LogicException('Academy collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}
