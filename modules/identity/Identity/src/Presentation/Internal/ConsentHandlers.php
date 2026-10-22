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
use Identity\Application\Consents\ConsentAuthorizationException;
use Identity\Application\Principals\ValidateActorCredential;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Support\Str;

/**
 * Owner handlers for identity.consent.*. Reads are confined to the exact tenant named by the envelope scope
 * (platform when school_id is null, otherwise that school), like the retired consent_service.* handlers.
 * grant/revoke are commands: the actor must be proven by the principal credential (request.actor_id equals the
 * credential account), the legal-representative rule stays in ConsentWriteAuthorizer, records are append-only and
 * a repeated operation_id is answered from the wire idempotency registry.
 */
final readonly class ConsentHandlers
{
    public const int MAX_TYPES = 20;

    public function __construct(
        private ConsentService $consents,
        private ConsentHistory $history,
        private TenantContext $tenant,
        private ValidateActorCredential $credentials,
    ) {}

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

    public function grant(OperationRequest $request): HandlerResult
    {
        return $this->write($request, fn (ConsentRequest $consent): ConsentRecord => $this->consents->grant($consent));
    }

    public function revoke(OperationRequest $request): HandlerResult
    {
        return $this->write($request, fn (ConsentRequest $consent): ConsentRecord => $this->consents->revoke($consent));
    }

    /** Command authority binding: the principal credential must prove request.actor_id for this caller service. */
    public function authorizeCommand(OperationRequest $request): string
    {
        $consent = self::consentRequest($request->payload['request'] ?? null);

        return 'consent:'.$this->principal($request, $consent).':'.$request->caller->service;
    }

    private function principal(OperationRequest $request, ConsentRequest $consent): string
    {
        $principal = is_string($request->actorCredential) ? $this->credentials->execute($request->actorCredential, $request->caller->service) : null;
        if ($principal === null) {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        if (! hash_equals($principal['account_id'], $consent->actorId)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/request/actor_id', 'reason' => 'identity.actor_not_principal']]);
        }

        return $principal['account_id'];
    }

    /** @param  Closure(ConsentRequest): ConsentRecord  $write */
    private function write(OperationRequest $request, Closure $write): HandlerResult
    {
        $consent = self::consentRequest($request->payload['request'] ?? null);
        $this->principal($request, $consent);

        return $this->within($request, $consent->schoolId, static function () use ($write, $consent): array {
            try {
                return self::record($write($consent)) ?? [];
            } catch (ConsentAuthorizationException $denied) {
                throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/request', 'reason' => $denied->getMessage()]]);
            }
        });
    }

    private static function consentRequest(mixed $data): ConsentRequest
    {
        if (! is_array($data)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/request', 'reason' => 'identity.request_required']]);
        }
        $school = ($data['school_id'] ?? null) === null ? null : self::uuid($data['school_id'], '/payload/request/school_id');
        $scope = ConsentScope::tryFrom(is_string($data['scope'] ?? null) ? $data['scope'] : '');
        if ($scope !== ($school === null ? ConsentScope::Platform : ConsentScope::School)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/request/scope', 'reason' => 'identity.consent_scope_mismatch']]);
        }
        foreach (['type', 'policy_version'] as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/request/'.$key, 'reason' => 'identity.string_required']]);
            }
        }
        $optional = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

        return new ConsentRequest(
            actorId: self::uuid($data['actor_id'] ?? null, '/payload/request/actor_id'),
            studentId: self::uuid($data['student_id'] ?? null, '/payload/request/student_id'),
            type: $data['type'],
            scope: $scope,
            schoolId: $school,
            policyVersion: $data['policy_version'],
            ip: $optional('ip'),
            userAgent: $optional('user_agent'),
            evidenceHash: $optional('evidence_hash'),
            selfConsentAge: is_int($data['self_consent_age'] ?? null) ? $data['self_consent_age'] : null,
            scopeType: $optional('scope_type'),
            scopeId: ($data['scope_id'] ?? null) === null ? null : self::uuid($data['scope_id'], '/payload/request/scope_id'),
        );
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
