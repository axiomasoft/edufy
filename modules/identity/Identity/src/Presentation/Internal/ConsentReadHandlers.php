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
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Support\Str;

/** The caller's allowlisted read is confined to the exact tenant in the envelope. */
final readonly class ConsentReadHandlers
{
    public function __construct(private ConsentService $consents, private ConsentHistory $history, private TenantContext $tenant) {}

    public function current(OperationRequest $request): HandlerResult
    {
        $school = $request->payload['school_id'];
        $scope = ConsentScope::tryFrom($request->payload['scope']);
        if ($scope !== ($school === null ? ConsentScope::Platform : ConsentScope::School)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->within($request, $school, fn (): ?array => self::record($this->consents->current(
            self::student($request), $request->payload['type'], $scope, $school,
        )));
    }

    public function currentScoped(OperationRequest $request): HandlerResult
    {
        $scopeId = $request->payload['scope_id'];
        if (! Str::isUuid($scopeId)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->within($request, $request->scope['id'], fn (): ?array => self::record($this->consents->currentScoped(
            self::student($request), $request->payload['type'], $request->payload['scope_type'], $scopeId,
        )));
    }

    public function isGranted(OperationRequest $request): HandlerResult
    {
        $school = $request->payload['school_id'] ?? null;

        return $this->within($request, $school, fn (): bool => $this->consents->isGranted(
            self::student($request), $request->payload['type'], $school,
        ));
    }

    public function revocations(OperationRequest $request): HandlerResult
    {
        $school = $request->payload['school_id'];

        return $this->within($request, $school, fn (): array => array_map(self::record(...), $this->history->revocations(
            self::student($request), $request->payload['type'], $school,
        )));
    }

    private function within(OperationRequest $request, ?string $school, Closure $read): HandlerResult
    {
        $type = $school === null ? 'platform' : 'school';
        if ($request->scope['owner'] !== 'identity' || $request->scope['type'] !== $type || $request->scope['id'] !== $school
            || ($school !== null && ! Str::isUuid($school))) {
            throw new WireException(ErrorCode::Invalid);
        }

        return new HandlerResult(['result' => $this->tenant->runFor(new TenantKey($type, $school), $read)]);
    }

    private static function student(OperationRequest $request): string
    {
        $student = $request->payload['student_id'];
        if (! Str::isUuid($student)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $student;
    }

    private static function record(?ConsentRecord $record): ?array
    {
        return $record === null ? null : [
            'id' => $record->id, 'actor_id' => $record->actorId, 'student_id' => $record->studentId,
            'type' => $record->type, 'school_id' => $record->schoolId, 'policy_version' => $record->policyVersion,
            'granted' => $record->granted, 'granted_at' => $record->grantedAt,
        ];
    }
}
