<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Support\Str;

/** Compatibility facade: callers keep the Identity reader, School remains the factual owner. */
final readonly class SchoolMembershipHandlers
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant) {}

    public function schoolIds(OperationRequest $request): HandlerResult
    {
        return $this->within($request, false, fn (): array => $this->memberships->schoolIds($this->user($request)));
    }

    public function inSchool(OperationRequest $request): HandlerResult
    {
        if (($request->payload['school_id'] ?? null) !== $request->scope['id']) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->within($request, true, function () use ($request): array {
            $facts = $this->memberships->inSchool($this->user($request), $request->payload['school_id']);

            return ['student' => $facts->student, 'parent' => $facts->parent, 'positions' => $facts->positions,
                'homeroom_class_ids' => $facts->homeroomClassIds];
        });
    }

    public function activeStaffUserIds(OperationRequest $request): HandlerResult
    {
        return $this->within($request, true, fn (): array => $this->memberships->activeStaffUserIds());
    }

    public function adminDirectorStaffUserIds(OperationRequest $request): HandlerResult
    {
        return $this->within($request, true, fn (): array => $this->memberships->adminDirectorStaffUserIds());
    }

    private function within(OperationRequest $request, bool $school, Closure $read): HandlerResult
    {
        if ($request->scope['owner'] !== 'identity' || $request->scope['type'] !== ($school ? 'school' : 'platform')
            || ($school && ! Str::isUuid($request->scope['id'] ?? '')) || (! $school && $request->scope['id'] !== null)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new HandlerResult(['result' => $this->tenant->runFor(new TenantKey($school ? 'school' : 'platform', $request->scope['id']), $read)]);
    }

    private function user(OperationRequest $request): string
    {
        $user = $request->payload['user_id'];
        if (! Str::isUuid($user)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $user;
    }
}
