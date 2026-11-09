<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Carbon\CarbonImmutable;
use Contingent\Contracts\ApprovedStaffFactReader;
use Contingent\Contracts\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\ClassTeachingEnumerator;
use SchoolOrg\Contracts\SchoolPermissionReader;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.actor_context.resolve: the memberships and permission roles of exactly one requested actor. A school scope
 * answers for that school only (the payload school must be the scope school); the platform scope (school_id null) lists
 * every school of the actor and gives no role (a role is decided in an explicit school only). decision_version is a hash
 * of the sorted facts plus the newest updated_at of the rows that carry one, so it changes with the facts and never
 * with the clock.
 */
final readonly class ActorContextHandlers
{
    public function __construct(
        private SchoolWireScope $scope,
        private TenantContext $tenant,
        private SchoolMembershipReader $memberships,
        private ApprovedStaffFactReader $verifications,
        private ClassTeachingEnumerator $teaching,
        private Container $container,
    ) {}

    public function resolve(OperationRequest $request): HandlerResult
    {
        $actorId = $request->payload['actor_id'] ?? null;
        $schoolId = $request->payload['school_id'] ?? null;
        $permissions = $request->payload['permissions'] ?? null;
        $purpose = $request->payload['purpose'] ?? null;
        if ($request->scope['owner'] !== 'school' || ($schoolId !== null && ! is_string($schoolId))) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        if (! is_string($actorId) || ! Str::isUuid($actorId)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/actor_id', 'reason' => 'school.actor_context_actor_required']]);
        }
        if (! is_array($permissions) || ! array_is_list($permissions) || count($permissions) > 50 || array_filter($permissions, fn (mixed $p): bool => is_string($p) && $p !== '') !== $permissions) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/permissions', 'reason' => 'school.actor_context_permissions_invalid']]);
        }
        if (! is_string($purpose) || $purpose === '') {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/purpose', 'reason' => 'school.actor_context_purpose_required']]);
        }
        /** @var list<string> $permissions */
        $permissions = array_values(array_unique($permissions));
        sort($permissions);

        return $this->scope->run($request, function () use ($actorId, $schoolId, $permissions): HandlerResult {
            $schoolIds = $schoolId === null ? $this->memberships->schoolIds($actorId) : [$schoolId];
            $latest = null;
            $memberships = [];
            foreach ($schoolIds as $id) {
                $entry = $this->tenant->runFor(new TenantKey('school', $id), function () use ($actorId, $id, &$latest): ?array {
                    return $this->membership($actorId, $id, $latest);
                });
                if ($entry !== null) {
                    $memberships[] = $entry;
                }
            }
            usort($memberships, fn (array $a, array $b): int => strcmp($a['school_id'], $b['school_id']));
            $roles = array_map(fn (string $permission): array => ['permission' => $permission, 'role' => $schoolId === null ? null : $this->role($actorId, $permission)], $permissions);
            $result = ['actor_id' => $actorId, 'memberships' => $memberships, 'roles' => $roles];

            return new HandlerResult(['result' => [...$result, 'decision_version' => 'v1:'.hash('sha256', json_encode([$result, $latest?->format('Y-m-d\TH:i:s.uP')], JSON_THROW_ON_ERROR))]]);
        });
    }

    /** @return array<string, mixed>|null Null when the actor has no membership in the school. */
    private function membership(string $actorId, string $schoolId, ?CarbonImmutable &$latest): ?array
    {
        $data = $this->memberships->inSchool($actorId, $schoolId);
        if (! $data->hasMembership()) {
            return null;
        }
        $verified = $data->positions === [] ? null : $this->verifications->approvedActiveStaff($actorId, $schoolId);
        $teaching = $this->teaching->teachingClasses($actorId);
        foreach ([$data->latestUpdate, $verified?->updatedAt, $teaching->latestUpdate] as $moment) {
            if ($moment !== null && ($latest === null || $moment->greaterThan($latest))) {
                $latest = $moment;
            }
        }
        $positions = array_values(array_unique($data->positions));
        sort($positions);
        $homeroom = array_values(array_unique($data->homeroomClassIds));
        sort($homeroom);

        return ['school_id' => $schoolId, 'student' => $data->student, 'parent' => $data->parent, 'staff' => $data->positions !== [],
            'staff_verified' => $verified !== null, 'positions' => $positions, 'homeroom_class_ids' => $homeroom, 'teaching_class_ids' => $teaching->classIds];
    }

    private function role(string $actorId, string $permission): ?string
    {
        // Resolved lazily: the owner binding is guarded and must not block the memberships.
        return $this->container->make(SchoolPermissionReader::class)->roleFor($actorId, $permission);
    }
}
