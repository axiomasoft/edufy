<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\CrisisStakeholderReader;
use Contingent\Contracts\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

/** Existing recipient resolution, confined to a currently enrolled subject of the explicit School owner. */
final readonly class CrisisStakeholderWireHandler
{
    public function __construct(private CrisisStakeholderReader $recipients, private SchoolMembershipReader $memberships, private TenantContext $tenant) {}

    public function recipientUserIds(OperationRequest $request): HandlerResult
    {
        if ($request->scope['owner'] !== 'school' || $request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $school = $request->scope['id'];

        return $this->tenant->runFor(new TenantKey('school', $school), function () use ($request, $school): HandlerResult {
            $student = $request->payload['student_id'];
            if (! $this->memberships->inSchool($student, $school)->student) {
                return new HandlerResult(['result' => []]);
            }

            return new HandlerResult(['result' => $this->recipients->recipientUserIds($student, $request->payload['roles'])]);
        });
    }
}
