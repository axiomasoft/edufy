<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Exception;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Support\Str;

/**
 * Owner handlers for identity.consent.*. Reads are confined to the exact tenant named by the envelope scope
 * (platform when school_id is null, otherwise that school), like the retired consent_service.* handlers.
 */
final readonly class ConsentHandlers
{
    public const int MAX_TYPES = 20;

    public function __construct(private ConsentService $consents, private ConsentHistory $history, private TenantContext $tenant) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        $student = self::uuid($payload['student_id'] ?? null, '/payload/student_id');
        $school = ($payload['school_id'] ?? null) === null ? null : self::uuid($payload['school_id'], '/payload/school_id');
        $types = self::types($payload['types'] ?? null);
        $scope = self::scope($payload['scope'] ?? null);
        $since = self::since($payload['revocations_since'] ?? null);

        return $this->within($request, $school, function () use ($student, $school, $types, $scope, $since): array {
            $consents = [];
            $revocations = [];
            foreach ($types as $type) {
                $current = $scope === null
                    ? $this->consents->current($student, $type, $school === null ? ConsentScope::Platform : ConsentScope::School, $school)
                    : $this->consents->currentScoped($student, $type, $scope['type'], $scope['id']);
                $consents[] = ['type' => $type, 'current' => self::record($current)];
                foreach ($this->history->revocations($student, $type, $school) as $revocation) {
                    if ($since === null || new DateTimeImmutable($revocation->grantedAt) >= $since) {
                        $revocations[] = self::record($revocation);
                    }
                }
            }

            return ['consents' => $consents, 'revocations' => $revocations];
        });
    }

    private function within(OperationRequest $request, ?string $school, Closure $operation): HandlerResult
    {
        $type = $school === null ? 'platform' : 'school';
        if ($request->scope['owner'] !== 'identity' || $request->scope['type'] !== $type || $request->scope['id'] !== $school) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope', 'reason' => 'identity.consent_scope_mismatch']]);
        }

        return new HandlerResult(['result' => $this->tenant->runFor(new TenantKey($type, $school), $operation)]);
    }

    /** @return list<string> */
    private static function types(mixed $types): array
    {
        if (! is_array($types) || ! array_is_list($types) || $types === [] || count($types) > self::MAX_TYPES) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/types', 'reason' => 'identity.types_1_20']]);
        }
        foreach ($types as $i => $type) {
            if (! is_string($type) || $type === '') {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/types/'.$i, 'reason' => 'identity.type_required']]);
            }
        }

        return array_values(array_unique($types));
    }

    /** @return array{type: string, id: string}|null */
    private static function scope(mixed $scope): ?array
    {
        if ($scope === null) {
            return null;
        }
        if (! is_array($scope) || ! is_string($scope['type'] ?? null) || $scope['type'] === '') {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/scope', 'reason' => 'identity.scope_invalid']]);
        }

        return ['type' => $scope['type'], 'id' => self::uuid($scope['id'] ?? null, '/payload/scope/id')];
    }

    private static function since(mixed $since): ?DateTimeImmutable
    {
        if ($since === null) {
            return null;
        }
        try {
            return is_string($since) ? new DateTimeImmutable($since) : throw new Exception;
        } catch (Exception) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/revocations_since', 'reason' => 'identity.datetime_required']]);
        }
    }

    private static function uuid(mixed $id, string $pointer): string
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => $pointer, 'reason' => 'identity.uuid_required']]);
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    private static function record(?ConsentRecord $record): ?array
    {
        return $record === null ? null : [
            'id' => $record->id, 'actor_id' => $record->actorId, 'student_id' => $record->studentId,
            'type' => $record->type, 'school_id' => $record->schoolId, 'policy_version' => $record->policyVersion,
            'granted' => $record->granted, 'granted_at' => $record->grantedAt,
        ];
    }
}
