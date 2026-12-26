<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Application\Profiles\ReadBillingProfile;
use Billing\Application\Profiles\TransitionLegalEntityStatus;
use Billing\Application\Profiles\UpsertBillingProfile;
use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Exceptions\BillingProfileConflictException;
use Billing\Domain\Exceptions\InvalidRequisitesException;
use Billing\Domain\Models\BillingProfile;
use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use WeakMap;

final class BillingProfileHandlers
{
    /** @var WeakMap<OperationRequest, array{actor: string, role: string}> */
    private WeakMap $authorized;

    /** @param Closure(string): WireClient $ownerClient */
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly UpsertBillingProfile $upsert,
        private readonly ReadBillingProfile $read,
        private readonly TransitionLegalEntityStatus $transition,
        private readonly Closure $ownerClient,
    ) {
        $this->authorized = new WeakMap;
    }

    public function authorizeCommand(OperationRequest $request): string
    {
        $type = LegalEntityOwnerType::from($request->payload['owner_type']);
        $id = strtolower($request->payload['owner_id']);
        $action = $request->payload['action'] ?? 'upsert';
        $authorization = $this->authorizeProfileAccess($request, $type, $id, $action);
        $this->authorized[$request] = $authorization;

        return hash('sha256', json_encode([
            $authorization['actor'], $authorization['role'], $request->scope['type'], $request->scope['id'],
            $type->value, $id, $action,
        ], JSON_THROW_ON_ERROR));
    }

    public function upsert(OperationRequest $request): HandlerResult
    {
        $type = LegalEntityOwnerType::from($request->payload['owner_type']);
        $id = strtolower($request->payload['owner_id']);
        $action = $request->payload['action'] ?? 'upsert';
        ['actor' => $actor, 'role' => $role] = $this->authorized[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $expected = $request->payload['expected_version'] ?? null;

        try {
            $profile = $this->tenant->runFor(TenantKey::platform(), fn (): BillingProfile => match ($action) {
                'upsert' => $this->upsert->execute(
                    $type, $id, $actor, $expected, $request->payload['requisites'],
                    selfService: $role === 'individual', draftOnly: $role === 'school_finance_admin',
                ),
                'verify' => $this->transition->execute($type, $id, $actor, $expected, LegalEntityStatus::Verified),
                'suspend' => $this->transition->execute($type, $id, $actor, $expected, LegalEntityStatus::Suspended),
                'archive' => $this->transition->execute($type, $id, $actor, $expected, LegalEntityStatus::Archived),
            });
        } catch (InvalidRequisitesException $error) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'billing.invalid_requisites', 'pointer' => '/payload/requisites/'.$error->getMessage()]]);
        } catch (BillingProfileConflictException $error) {
            throw new WireException(ErrorCode::Conflict, [['reason' => $error->getMessage()]]);
        } catch (AuthorizationException) {
            throw new WireException(ErrorCode::Forbidden);
        } catch (ModelNotFoundException) {
            throw new WireException(ErrorCode::NotFound);
        } catch (QueryException $error) {
            if (in_array($error->errorInfo[0] ?? null, ['23503', '23514'], true)) {
                throw new WireException(ErrorCode::Invalid, [['reason' => 'billing.invalid_profile_reference_or_requisites']]);
            }

            throw $error;
        }

        return $this->result($profile);
    }

    public function read(OperationRequest $request): HandlerResult
    {
        $type = LegalEntityOwnerType::from($request->payload['owner_type']);
        $id = strtolower($request->payload['owner_id']);
        $authorization = $this->authorizeProfileAccess($request, $type, $id, 'read');
        $profile = $this->tenant->runFor(TenantKey::platform(), fn (): ?BillingProfile => $this->read->execute($type, $id));
        if ($profile === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($authorization['role'] === 'individual' && $profile->legalEntity->entity_kind !== LegalEntityKind::Individual) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->result($profile);
    }

    /** @return array{actor: string, role: string} */
    private function authorizeProfileAccess(OperationRequest $request, LegalEntityOwnerType $type, string $id, string $action): array
    {
        $scope = $request->scope;
        $operation = $action === 'read' ? 'read' : 'upsert';
        if ($scope['owner'] !== 'commerce' || $scope['purpose'] !== 'billing_profiles.'.$operation || $request->actorCredential === null) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $client = new PrincipalClient(($this->ownerClient)('identity'));
        $principal = $client->validate('commerce', new CallContext(
            CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $request->actorCredential,
        ));
        $actor = $principal->facts['account_id'] ?? null;
        if ($principal->denied() || ! is_string($actor) || ! Str::isUuid($actor)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $actor = strtolower($actor);
        $scopeId = $scope['id'] === null ? null : strtolower($scope['id']);
        // Commerce-owned grants are provisioned by the service operator. Wire input never assigns roles.
        $grants = config('commerce.wire.billing_profile_grants', []);
        foreach ($grants[$actor] ?? [] as $grant) {
            if (($grant['id'] ?? null) !== $scopeId || ($grant['scope'] ?? null) !== $scope['type']) {
                continue;
            }
            $role = $grant['role'] ?? '';
            $edit = $action === 'read' || $action === 'upsert';
            $allowed = match ($role) {
                'platform_finance_admin' => $scope['type'] === 'platform' && $scopeId === null,
                'school_finance_admin' => $scope['type'] === 'school' && $type === LegalEntityOwnerType::School && $scopeId === $id && $edit,
                'ministry_finance_officer' => $scope['type'] === 'ministry' && $scopeId !== null
                    && (($type === LegalEntityOwnerType::Ministry && $scopeId === $id && $edit)
                        || ($type === LegalEntityOwnerType::School && in_array($action, ['read', 'verify'], true)
                            && $this->isSubordinatePublicSchool($request, $id, $scopeId))),
                'individual' => $scope['type'] === 'person' && $scopeId === $id && $actor === $id && $type->allowsIndividual() && $edit,
                'private_tutor' => $scope['type'] === 'person' && $scopeId === $id && $actor === $id && $type === LegalEntityOwnerType::Tutor && $edit,
                default => false,
            };

            if ($allowed) {
                if ($role === 'school_finance_admin' && $action === 'upsert') {
                    $status = $this->tenant->runFor(
                        TenantKey::platform(),
                        fn (): ?LegalEntityStatus => $this->read->execute($type, $id)?->legalEntity->status,
                    );
                    if (! UpsertBillingProfile::allowsDraftUpsert($status)) {
                        throw new WireException(ErrorCode::Forbidden);
                    }
                }
                if ($role === 'individual' && $action === 'upsert' && $request->payload['requisites']['entity_kind'] !== LegalEntityKind::Individual->value) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                if ($type === LegalEntityOwnerType::Tutor && ($request->payload['requisites']['entity_kind'] ?? null) === LegalEntityKind::Individual->value) {
                    throw new WireException(ErrorCode::Forbidden);
                }

                return ['actor' => $actor, 'role' => $role];
            }
        }

        throw new WireException(ErrorCode::Forbidden);
    }

    private function isSubordinatePublicSchool(OperationRequest $request, string $schoolId, string $ministryId): bool
    {
        $reply = ($this->ownerClient)('school')->call('school.billing_profile.read', ['school_id' => $schoolId], new CallContext(
            CallContext::uuid(), $request->correlationId,
            ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'billing_profile.read'],
        ));
        $school = $reply->data['result'] ?? [];

        return $reply->ok() && ! $reply->pending() && ($school['school_id'] ?? null) === $schoolId
            && ($school['ministry_id'] ?? null) === $ministryId
            && ($school['billing_classification_status'] ?? null) === 'classified'
            && in_array($school['ownership_kind'] ?? null, ['public_municipal', 'public_regional', 'public_federal', 'autonomous'], true);
    }

    private function result(BillingProfile $profile): HandlerResult
    {
        $entity = $profile->legalEntity;

        return new HandlerResult(['result' => [
            'legal_entity_id' => $entity->id,
            'billing_profile_id' => $profile->id,
            'owner_type' => $entity->owner_type->value,
            'owner_id' => $entity->owner_id,
            'status' => $entity->status->value,
            'version' => $entity->version,
            'billium_account_ref' => $profile->billium_account_ref,
            'requisites' => $profile->requisites(),
        ]], revision: $entity->version);
    }
}
