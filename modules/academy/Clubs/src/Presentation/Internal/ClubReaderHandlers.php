<?php

declare(strict_types=1);

namespace Clubs\Presentation\Internal;

use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

/**
 * C3.1: academy.club_leadership.can_lead and academy.club_membership_reader.* for the community messenger gate.
 * Clubs are school rows: every call is school-scoped and runs in that tenant; an unknown club answers false.
 */
final readonly class ClubReaderHandlers
{
    public function __construct(private TenantContext $tenant, private ClubLeadership $leadership, private ClubMembershipReader $members) {}

    public function canLead(OperationRequest $request): HandlerResult
    {
        return $this->inSchool($request, fn (): bool => $this->leadership->canLead(self::id($request, 'user_id'), self::id($request, 'club_id')));
    }

    public function isActiveMember(OperationRequest $request): HandlerResult
    {
        return $this->inSchool($request, fn (): bool => $this->members->isActiveMember(self::id($request, 'student_id'), self::id($request, 'club_id')));
    }

    public function belongsToSchool(OperationRequest $request): HandlerResult
    {
        $school = self::id($request, 'school_id');
        if ($school !== $request->scope['id']) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'academy.tenant_mismatch']]);
        }

        return $this->inSchool($request, fn (): bool => $this->members->belongsToSchool(self::id($request, 'club_id'), $school));
    }

    /** @param callable(): bool $read */
    private function inSchool(OperationRequest $request, callable $read): HandlerResult
    {
        $school = $request->scope['id'] ?? null;
        if ($request->scope['type'] !== 'school' || ! is_string($school) || ! Str::isUuid($school)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'academy.school_scope_required']]);
        }

        return new HandlerResult(['result' => $this->tenant->runFor(new TenantKey('school', $school), $read)]);
    }

    private static function id(OperationRequest $request, string $key): string
    {
        $id = $request->payload[$key] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'academy.uuid_required']]);
        }

        return $id;
    }
}
