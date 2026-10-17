<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\PlatformBanStaffMembership;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C1.1: school.platform_ban_staff_membership.* over the existing PlatformBanStaffMembership use case (consumer:
 * moderation). Per-school calls run in that school's scope; all-schools calls only in the platform scope.
 */
final readonly class StaffMembershipWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private PlatformBanStaffMembership $memberships) {}

    public function authorizeCommand(OperationRequest $request): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('School wire commands require no caller transaction.');
        }

        return $this->revalidateCommand($request);
    }

    /** Autonomous Moderation authority; no remote facts or actor credentials are needed or retained. */
    public function revalidateCommand(OperationRequest $request): string
    {
        if ($request->caller->service !== 'moderation') {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (str_ends_with($request->operation->id, '_for_school')) {
            $this->scope->assertSchool($request, (string) $request->payload['school_id']);
        } else {
            $this->scope->assertPlatform($request);
            if ($request->scope['id'] !== null) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }

        return 'service:'.$request->caller->service;
    }

    public function deactivateAllForUser(OperationRequest $request): HandlerResult
    {
        $this->scope->assertPlatform($request);

        return $this->run($request, function () use ($request): HandlerResult {
            $this->memberships->deactivateAllForUser((string) $request->payload['user_id']);

            return new HandlerResult([]);
        });
    }

    public function deactivateForSchool(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->run($request, function () use ($request, $schoolId): HandlerResult {
            $this->memberships->deactivateForSchool((string) $request->payload['user_id'], $schoolId);

            return new HandlerResult([]);
        });
    }

    public function restoreAllForUser(OperationRequest $request): HandlerResult
    {
        $this->scope->assertPlatform($request);

        return $this->run($request, function () use ($request): HandlerResult {
            $this->memberships->restoreAllForUser((string) $request->payload['user_id']);

            return new HandlerResult([]);
        });
    }

    public function restoreForSchool(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->run($request, function () use ($request, $schoolId): HandlerResult {
            $this->memberships->restoreForSchool((string) $request->payload['user_id'], $schoolId);

            return new HandlerResult([]);
        });
    }

    /** Roll back partial local effects before WireKernel retains a terminal business error. */
    private function run(OperationRequest $request, callable $operation): HandlerResult
    {
        return $this->scope->run($request, fn (): HandlerResult => DB::transaction($operation));
    }
}
