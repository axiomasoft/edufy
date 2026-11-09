<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\CrisisStakeholderReader;
use Contingent\Contracts\SchoolAudienceReader;
use Contingent\Contracts\SchoolMembershipReader;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\SchoolPermissionReader;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.audience.resolve: recipient ids of one school audience selector, ids only. Every selector runs in the caller's
 * school tenant; a payload school must be the scope school and a foreign class or student resolves to nobody.
 */
final readonly class AudienceHandlers
{
    private const string CONTRIBUTED = 'club_vetting_recipients';

    private const array SELECTORS = ['school_staff', 'school_admins', 'school_students', 'class_students', 'class_teachers', 'permission_holders', 'crisis_stakeholders'];

    public function __construct(
        private SchoolWireScope $scope,
        private SchoolAudienceReader $audience,
        private SchoolMembershipReader $memberships,
        private CrisisStakeholderReader $stakeholders,
        private Container $container,
        private AudienceContributions $contributions,
    ) {}

    public function resolve(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->payload['school_id'] ?? null;
        $selector = $request->payload['selector'] ?? null;
        if ($selector === self::CONTRIBUTED) {
            return $this->contributed($request, $selector, $schoolId);
        }
        if (! is_string($schoolId) || $request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        if (! is_string($selector) || ! in_array($selector, self::SELECTORS, true)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/selector', 'reason' => 'school.audience_selector_unknown']]);
        }

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => [
            'actor_ids' => array_values(array_map('strval', $this->actorIds($request, $selector, $schoolId))),
            'complete' => true,
        ]]));
    }

    /** The selector another module contributes: school or platform scope, and the payload school must equal the scope school (null = platform). */
    private function contributed(OperationRequest $request, string $selector, mixed $schoolId): HandlerResult
    {
        if (($schoolId !== null && ! is_string($schoolId)) || $request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        $resolver = $this->contributions->for($selector);
        if ($resolver === null) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.dependency_unavailable']]);
        }

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => [
            'actor_ids' => array_values(array_map('strval', $resolver($request, $schoolId))),
            'complete' => true,
        ]]));
    }

    /** @return list<string> */
    private function actorIds(OperationRequest $request, string $selector, string $schoolId): array
    {
        return match ($selector) {
            'school_staff' => $this->audience->schoolStaffUserIds($schoolId),
            'school_admins' => $this->memberships->adminDirectorStaffUserIds(),
            'school_students' => $this->audience->schoolStudentIds($schoolId),
            'class_students' => $this->audience->classStudentIds($this->uuid($request, 'class_id'), ($request->payload['include_historical'] ?? false) === true),
            'class_teachers' => $this->audience->classTeacherUserIds($this->uuid($request, 'class_id')),
            'permission_holders' => $this->permissionHolders($request),
            default => $this->crisisStakeholders($request, $schoolId),
        };
    }

    /** @return list<string> */
    private function permissionHolders(OperationRequest $request): array
    {
        $permission = $request->payload['permission'] ?? null;
        if (! is_string($permission) || $permission === '') {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/permission', 'reason' => 'school.audience_permission_required']]);
        }

        // Resolved lazily: the owner binding is guarded and must not block the other selectors.
        return $this->container->make(SchoolPermissionReader::class)->actorIdsFor($permission);
    }

    /** @return list<string> Recipients of a currently enrolled subject of this school only. */
    private function crisisStakeholders(OperationRequest $request, string $schoolId): array
    {
        $student = $this->uuid($request, 'student_id');
        $roles = $request->payload['roles'] ?? [];
        if (! is_array($roles) || ! array_is_list($roles) || array_filter($roles, 'is_string') !== $roles) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/roles', 'reason' => 'school.audience_roles_invalid']]);
        }
        if (! $this->memberships->inSchool($student, $schoolId)->student) {
            return [];
        }

        return $this->stakeholders->recipientUserIds($student, $roles);
    }

    private function uuid(OperationRequest $request, string $field): string
    {
        $value = $request->payload[$field] ?? null;
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$field, 'reason' => 'school.audience_'.$field.'_required']]);
        }

        return $value;
    }
}
