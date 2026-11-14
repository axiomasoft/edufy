<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Identity\Application\Sessions\IdentityAudience;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Online check of an opaque actor credential.
 * A trusted actor id is not accepted. The answer has no PII and is not cached.
 */
final class ValidateActorCredential
{
    public function __construct(private SchoolCredentialPolicy $school) {}

    /** @return array{account_id: string, session_revision: int, principal_revision: int, expires_at: string, credential_type?: string, school_id?: string, operation?: ?string}|null */
    public function execute(#[SensitiveParameter] string $secret, string $audience, ?string $schoolId = null, ?string $operation = null): ?array
    {
        if ($secret === '' || $audience === '') {
            return null;
        }
        $row = ActorCredential::query()->where('credential_hash', hash('sha256', $secret))->first();
        if (! $row instanceof ActorCredential || ! hash_equals($row->credential_hash, hash('sha256', $secret))) {
            return null;
        }
        if (! $this->current($row, $audience)) {
            return null;
        }
        $authorization = $row->authorization;
        if ($authorization === null) {
            // Only an actual unscoped session record is legacy. JSON null or a child with
            // missing authorization must never fall back to session authentication.
            if ($row->getRawOriginal('authorization') !== null || $row->source_credential_id !== null) {
                return null;
            }
            // AI still authorizes legacy actors itself. Context is not attested for this type.
            if (($schoolId !== null || $operation !== null) && ($audience !== 'ai'
                || $schoolId === null || ! Str::isUuid($schoolId)
                || ! in_array($operation, ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide'], true))) {
                return null;
            }
        } elseif (! $this->authorized($row, $schoolId, $operation)) {
            return null;
        }

        $facts = [
            'account_id' => $row->account_id,
            'session_revision' => $row->session_revision,
            'principal_revision' => $row->principal_revision,
            'expires_at' => $row->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
        // Preserve the existing response shape for context-free legacy consumers.
        if ($schoolId !== null) {
            $facts['credential_type'] = $authorization === null ? 'legacy_session' : ($audience === 'ai' ? 'delegated_ai' : 'school_source');
        }

        return $authorization === null ? $facts : [...$facts, 'school_id' => $schoolId, 'operation' => $operation];
    }

    private function current(ActorCredential $row, string $audience): bool
    {
        if ($row->audience !== $audience || $row->revoked_at !== null || $row->expires_at->lessThanOrEqualTo(now())) {
            return false;
        }
        $session = LoginSession::query()->whereKey($row->session_id)->first();
        if ($session === null || $session->account_id !== $row->account_id || $session->audience !== IdentityAudience::NAME
            || $session->revoked_at !== null || $session->expires_at->lessThanOrEqualTo(now()) || $session->revision !== $row->session_revision) {
            return false;
        }
        $user = User::query()->find($row->account_id);
        if ($user === null || $user->merged_into_id !== null || $user->blocked_at !== null || $user->deleted_at !== null) {
            return false;
        }
        if ($user->principal_revision !== $row->principal_revision) {
            return false;
        }

        return true;
    }

    private function authorized(ActorCredential $row, ?string $schoolId, ?string $operation): bool
    {
        $scope = $row->authorization;
        if (! is_array($scope) || $schoolId === null || ($scope['school_id'] ?? null) !== $schoolId
            || ! is_array($scope['operations'] ?? null) || ! array_is_list($scope['operations'])
            || ! SchoolCredentialPolicy::validPermissions($scope['permissions'] ?? null)) {
            return false;
        }
        if ($row->audience === 'school') {
            if ($row->source_credential_id !== null || $scope['operations'] !== [] || $operation !== null) {
                return false;
            }
        } elseif ($row->audience === 'ai') {
            // No issuer exposes this path. These are storage/consumption invariants for a future policy-backed issuer.
            if ($row->source_credential_id === null || $operation === null || ! in_array($operation, $scope['operations'], true)) {
                return false;
            }
            foreach ($scope['operations'] as $allowed) {
                if (! in_array($allowed, ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide'], true)) {
                    return false;
                }
            }
            $source = ActorCredential::query()->find($row->source_credential_id);
            if ($source === null || ! $this->current($source, 'school') || $source->source_credential_id !== null
                || $source->account_id !== $row->account_id || $source->session_id !== $row->session_id
                || $source->session_revision !== $row->session_revision || $source->principal_revision !== $row->principal_revision
                || $row->expires_at->greaterThan($source->expires_at)
                || ! SchoolCredentialPolicy::validPermissions($source->authorization['permissions'] ?? null)
                || array_diff($scope['permissions'], $source->authorization['permissions']) !== []
                || ! $this->authorized($source, $schoolId, null)) {
                return false;
            }
        } else {
            return false;
        }

        return $this->school->allows($row->account_id, $schoolId, $scope['permissions'])
            && $this->stillCurrent($row)
            && (! isset($source) || $this->stillCurrent($source));
    }

    private function stillCurrent(ActorCredential $row): bool
    {
        $fresh = $row->fresh();

        return $fresh !== null && $fresh->getAttributes() === $row->getAttributes() && $this->current($fresh, $row->audience);
    }
}
