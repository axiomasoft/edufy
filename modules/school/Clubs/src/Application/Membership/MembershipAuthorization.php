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

    private ?string $bracket = null;

    /** @var array<string, mixed>|null */
    private ?array $current = null;

    public function __construct(
        private readonly ParentRelationshipReader|Closure|null $parents = null,
    ) {}

    /** @var array<string, mixed>|null One owner observation made by prepare() at level 0, consumed by the exact matching run(). */
    private ?array $prepared = null;

    /**
     * Owner observation (Identity/settings IO included) for a command whose atomic phase is opened by the caller, e.g. the
     * wire command registry. Requires no transaction now; the matching run() inside that transaction only revalidates
     * the local bindings under lock and never reads the owner again. Anything else inside a transaction is still refused.
     *
     * @param  array<string, mixed>  $payload
     */
    public function prepare(string $edge, ?string $membershipId, ?string $actorId, array $payload, ?string $requestKey = null): void
    {
        $this->prepared = null;
        if (DB::connection()->transactionLevel() !== 0 || $this->running) {
            throw new LogicException('Club membership owner reads require no caller transaction or nested membership operation.');
        }
        $this->running = true;
        try {
            $this->prepared = $this->observeCurrent($edge, $membershipId, $actorId, $payload) + ['requestKey' => $requestKey];
        } finally {
            $this->running = false;
        }
    }

    public function discardPrepared(): void
    {
        $this->prepared = null;
    }

    /**
     * One-shot execution bracket of the admitted request: only inside it, and only for the same request key, the prepared
     * observation may be adopted by one matching run() under a caller-opened transaction. The bracket and any unconsumed
     * observation are cleared on every outcome, so a skipped change() (stored replay, conflict) leaves nothing to adopt.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function adopting(string $requestKey, Closure $operation): mixed
    {
        if ($this->bracket !== null) {
            throw new LogicException('Club membership adoption bracket is not reentrant.');
        }
        $this->bracket = $requestKey;
        try {
            return $operation();
        } finally {
            $this->bracket = null;
            $this->prepared = null;
        }
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(string $edge, ?string $membershipId, ?string $actorId, array $payload, Closure $operation): mixed
    {
        $inTransaction = DB::connection()->transactionLevel() !== 0;
        $prepared = $this->prepared;
        $matching = $prepared !== null && $this->bracket !== null && $prepared['requestKey'] === $this->bracket
            && $prepared['tenant'] == app(TenantContext::class)->key() && $prepared['edge'] === $edge && $prepared['membershipId'] === $membershipId
            && $prepared['actorId'] === $actorId && $prepared['payload'] === $payload;
        if ($this->running || ($inTransaction && ! $matching)) {
            throw new LogicException('Club membership owner reads require no caller transaction or nested membership operation.');
        }
        // Any run() consumes the token: adopted at most once, never left for an unrelated later call.
        $this->prepared = null;

        $this->running = true;
        try {
            if ($inTransaction) {
                return $this->commit($prepared, $operation);
            }
            $observation = $this->observeCurrent($edge, $membershipId, $actorId, $payload);

            return DB::transaction(fn (): mixed => $this->commit($observation, $operation));
        } finally {
            $this->running = false;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function observeCurrent(string $edge, ?string $membershipId, ?string $actorId, array $payload): array
    {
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

        return compact('edge', 'membershipId', 'actorId', 'payload', 'tenant', 'subject', 'clubFacts', 'leaderEdge', 'leadership', 'guard', 'policy');
    }

    /**
     * Local revalidation under lock inside the (caller-opened or own) atomic phase, then the operation. No owner IO here.
     *
     * @param  array<string, mixed>  $observed
     */
    private function commit(array $observed, Closure $operation): mixed
    {
        ['edge' => $edge, 'membershipId' => $membershipId, 'actorId' => $actorId, 'payload' => $payload, 'tenant' => $tenant, 'subject' => $subject,
            'clubFacts' => $clubFacts, 'leaderEdge' => $leaderEdge, 'leadership' => $leadership, 'guard' => $guard, 'policy' => $policy] = $observed;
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
            ServiceCatalog::requireCapability('school.membership.parent_relationship', 'school');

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
            throw new LogicException('School collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}
