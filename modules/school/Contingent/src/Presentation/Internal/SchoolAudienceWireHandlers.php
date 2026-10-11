<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\SchoolAudienceReader;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C1.2: school.school_audience.* (consumer: community). Every read runs in the caller's school scope; a payload school
 * must be the scope school and a class of another school is not found. Ids only, no profile fields.
 */
final readonly class SchoolAudienceWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private SchoolAudienceReader $audience) {}

    public function isStudentEnrolled(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->audience->isStudentEnrolled((string) $request->payload['student_id'], $schoolId)]));
    }

    public function classStudentIds(OperationRequest $request): HandlerResult
    {
        $this->requireSchoolScope($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->audience->classStudentIds((string) $request->payload['class_id'], (bool) $request->payload['include_historical'])]));
    }

    public function classTeacherUserIds(OperationRequest $request): HandlerResult
    {
        $this->requireSchoolScope($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->audience->classTeacherUserIds((string) $request->payload['class_id'])]));
    }

    public function schoolStudentIds(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->audience->schoolStudentIds($schoolId)]));
    }

    public function schoolStaffUserIds(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->audience->schoolStaffUserIds($schoolId)]));
    }

    public function classArchiveFacts(OperationRequest $request): HandlerResult
    {
        $this->requireSchoolScope($request);

        return $this->scope->run($request, function () use ($request): HandlerResult {
            $facts = $this->audience->classArchiveFacts((string) $request->payload['class_id']);
            if ($facts === null) {
                throw new WireException(ErrorCode::NotFound, [['pointer' => '/payload/class_id', 'reason' => 'school.class_not_found']]);
            }

            return new HandlerResult(['result' => $facts]);
        });
    }

    /** Class reads are answered only inside one school tenant (no platform-wide roster). */
    private function requireSchoolScope(OperationRequest $request): void
    {
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
    }
}
