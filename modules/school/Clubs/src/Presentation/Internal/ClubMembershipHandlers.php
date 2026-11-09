<?php

declare(strict_types=1);

namespace Clubs\Presentation\Internal;

use Clubs\Application\Membership\MembershipAuthorization;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipReader;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Enums\ClubMemberStatus;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.club_membership.read / .change over the existing Clubs contracts (replaces the club leadership/membership
 * reader operations and memberships.read/change). School scope only; a club of another school is simply unknown.
 * `revision` is derived from the membership rows of the actor in the club: every created row, activation and
 * closing adds one, so any membership transition raises it and nothing lowers it.
 */
final readonly class ClubMembershipHandlers
{
    public function __construct(
        private SchoolWireScope $scope,
        private ClubLeadership $leadership,
        private ClubMembershipReader $members,
        private ClubMembershipService $memberships,
        private MembershipAuthorization $authorization,
    ) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $school = $this->school($request);
        $club = self::id($request, 'club_id');
        $actor = self::id($request, 'actor_id');
        $requested = $request->payload['school_id'] ?? null;
        if ($requested !== null && (! is_string($requested) || ! Str::isUuid($requested))) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/school_id', 'reason' => 'school.uuid_required']]);
        }
        if ($requested !== null) {
            $this->scope->assertSchool($request, $requested);
        }

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => [
            'belongs_to_school' => $requested === null ? null : $this->members->belongsToSchool($club, $school),
            'active_member' => $this->members->isActiveMember($actor, $club),
            'can_lead' => $this->leadership->canLead($actor, $club),
            'revision' => $this->revision($club, $actor),
        ]]));
    }

    /** Only the student's own join/leave with the current owner policy; the service-only binding grants nothing else. */
    public function authorizeCommand(OperationRequest $request): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('School wire commands require no caller transaction.');
        }

        return $this->revalidateCommand($request);
    }

    public function revalidateCommand(OperationRequest $request): string
    {
        $this->school($request);

        return 'service:'.$request->caller->service;
    }

    /**
     * Owner admission before the registry's atomic phase: the Identity/settings reads of the membership edge happen here,
     * outside any SQL lock; the writer then only revalidates local bindings inside the command transaction.
     */
    public function prepareCommand(OperationRequest $request, string $hash, string $binding): void
    {
        $this->school($request);
        $club = self::id($request, 'club_id');
        $student = self::id($request, 'student_id');
        $action = $request->payload['action'] ?? null;
        if (! in_array($action, ['join', 'leave'], true)) {
            return;
        }
        $this->scope->run($request, function () use ($request, $club, $student, $action): HandlerResult {
            $this->authorization->discardPrepared();
            if (Club::query()->whereKey($club)->exists()) {
                $open = $this->open($club, $student);
                if ($action === 'join' && $open === null) {
                    $this->authorization->prepare('club.request', null, $student, ['club_id' => $club, 'student_id' => $student, 'created_by' => $student], self::requestKey($request));
                } elseif ($action === 'leave' && $open instanceof ClubMember) {
                    $this->authorization->prepare($open->status === ClubMemberStatus::Pending ? 'club.withdraw' : 'club.leave', $open->id, $student, [], self::requestKey($request));
                }
            }

            return new HandlerResult([]);
        });
    }

    public function change(OperationRequest $request): HandlerResult
    {
        $this->school($request);
        $club = self::id($request, 'club_id');
        $student = self::id($request, 'student_id');
        $action = $request->payload['action'] ?? null;
        if (! in_array($action, ['join', 'leave'], true)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/action', 'reason' => 'school.club_membership_action']]);
        }

        // The writer's owner reads precede its locks: prepareCommand made them before the registry transaction.
        // The prepared observation is adoptable only inside this request-owned bracket.
        try {
            return $this->authorization->adopting(self::requestKey($request), fn (): HandlerResult => $this->scope->run($request, function () use ($club, $student, $action): HandlerResult {
                if (! Club::query()->whereKey($club)->exists()) {
                    throw new WireException(ErrorCode::NotFound, [['pointer' => '/payload/club_id', 'reason' => 'school.club_unknown']]);
                }
                $open = $this->open($club, $student);
                if ($action === 'join' && $open === null) {
                    $this->memberships->request($club, $student, $student);
                } elseif ($action === 'leave' && $open instanceof ClubMember) {
                    $open->status === ClubMemberStatus::Pending
                        ? $this->memberships->withdraw($open->id, $student)
                        : $this->memberships->leave($open->id, $student);
                }

                return new HandlerResult(['result' => ['revision' => $this->revision($club, $student)]]);
            }));
        } finally {
            $this->authorization->discardPrepared();
        }
    }

    /** Identity of the admitted request: operation id, caller, scope and payload. */
    private static function requestKey(OperationRequest $request): string
    {
        return hash('sha256', json_encode([$request->operation->id, $request->caller->service, $request->operationId, $request->scope, $request->payload], JSON_THROW_ON_ERROR));
    }

    private function open(string $club, string $student): ?ClubMember
    {
        return ClubMember::query()->where('club_id', $club)->where('student_id', $student)
            ->whereIn('status', [ClubMemberStatus::Pending, ClubMemberStatus::Active])->first();
    }

    private function revision(string $club, string $student): int
    {
        $revision = 0;
        foreach (ClubMember::query()->where('club_id', $club)->where('student_id', $student)->get(['joined_at', 'left_at']) as $row) {
            $revision += 1 + ($row->joined_at !== null ? 1 : 0) + ($row->left_at !== null ? 1 : 0);
        }

        return $revision;
    }

    private function school(OperationRequest $request): string
    {
        $school = $request->scope['id'] ?? null;
        if ($request->scope['type'] !== 'school' || ! is_string($school) || ! Str::isUuid($school)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }

        return $school;
    }

    private static function id(OperationRequest $request, string $key): string
    {
        $id = $request->payload[$key] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'school.uuid_required']]);
        }

        return $id;
    }
}
