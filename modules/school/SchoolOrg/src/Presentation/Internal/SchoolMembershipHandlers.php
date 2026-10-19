<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Contingent\Contracts\SchoolMembershipReader;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

/** Existing Contingent facts, served by their School owner. A school list is a selector, never a grant. */
final readonly class SchoolMembershipHandlers
{
    public function __construct(private SchoolMembershipReader $memberships, private SchoolWireScope $scope) {}

    public function schoolIds(OperationRequest $request): HandlerResult
    {
        $this->owner($request);
        $this->scope->assertPlatform($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->memberships->schoolIds($this->user($request))]));
    }

    public function inSchool(OperationRequest $request): HandlerResult
    {
        $this->school($request);
        $this->scope->assertSchool($request, $request->payload['school_id']);

        return $this->scope->run($request, function () use ($request): HandlerResult {
            $facts = $this->memberships->inSchool($this->user($request), $request->payload['school_id']);

            return new HandlerResult(['result' => ['student' => $facts->student, 'parent' => $facts->parent,
                'positions' => $facts->positions, 'homeroom_class_ids' => $facts->homeroomClassIds]]);
        });
    }

    public function activeStaffUserIds(OperationRequest $request): HandlerResult
    {
        $this->school($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->memberships->activeStaffUserIds()]));
    }

    public function adminDirectorStaffUserIds(OperationRequest $request): HandlerResult
    {
        $this->school($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->memberships->adminDirectorStaffUserIds()]));
    }

    private function school(OperationRequest $request): void
    {
        $this->owner($request);
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    private function owner(OperationRequest $request): void
    {
        if ($request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    private function user(OperationRequest $request): string
    {
        $id = $request->payload['user_id'];
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $id;
    }
}
