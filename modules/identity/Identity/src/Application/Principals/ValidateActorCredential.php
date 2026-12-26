<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Identity\Application\Sessions\IdentityAudience;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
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
        if ($audience !== 'school' && $schoolId === null && $row->source_credential_id === null && is_array($authorization)
            && is_string($authorization['school_id'] ?? null)
            && SchoolCredentialPolicy::allowsAudience($audience, $authorization['permissions'] ?? null)) {
            $schoolId = $authorization['school_id'];
        }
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
        } elseif (($authorization['type'] ?? null) === 'async_run_delegation' || ! $this->authorized($row, $schoolId, $operation)) {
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
            $facts['credential_type'] = $authorization === null ? 'legacy_session' : ($row->source_credential_id === null ? 'school_source' : 'delegated_ai');
        }

        return $authorization === null ? $facts : [...$facts, 'school_id' => $schoolId, 'operation' => $operation];
    }

    public function delegateAsyncRun(#[SensitiveParameter] string $credential, string $caller, array $request): ?array
    {
        $schoolId = $request['school_id'];
        $permissions = $request['permissions'];
        $source = ActorCredential::query()->where('credential_hash', hash('sha256', $credential))->first();
        if ($caller !== 'files' || $source === null || ! $this->current($source, 'school')
            || ! $this->authorized($source, $schoolId, null)
            || $permissions !== ['app.vaulter.ai.use']
            || array_diff($permissions, $source->authorization['permissions']) !== []
            || $request['audience'] !== 'ai' || ! Str::isUuid($request['run_id'])
            || $request['operations'] === [] || array_diff($request['operations'], ['ai.runs.request', 'ai.runs.read', 'ai.runs.events.read']) !== []
            || $request['ttl_seconds'] < 30 || $request['ttl_seconds'] > 900) {
            return null;
        }

        return DB::transaction(function () use ($source, $caller, $schoolId, $permissions, $request): ?array {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['async_run:'.$schoolId.':'.$request['run_id']]);
            $locked = ActorCredential::query()->whereKey($source->id)->lockForUpdate()->first();
            if ($locked === null || ! $this->stillCurrent($source)) {
                return null;
            }
            $now = now();
            $session = LoginSession::query()->whereKey($source->session_id)->lockForUpdate()->firstOrFail();
            if ($session->revoked_at !== null || $session->revision !== $source->session_revision || $session->expires_at->lte($now)) {
                return null;
            }
            $expires = $now->copy()->addSeconds($request['ttl_seconds'])->min($source->expires_at)->min($session->expires_at);
            $previous = ActorCredential::query()->where('authorization->type', 'async_run_delegation')
                ->where('authorization->school_id', $schoolId)->where('authorization->run_id', $request['run_id']);
            $prior = (clone $previous)->first();
            if ($prior !== null && ($prior->account_id !== $source->account_id || $prior->source_credential_id !== $source->id)) {
                return null;
            }
            // Reissuance after a lost query response rotates the unrecoverable secret.
            $previous->whereNull('revoked_at')->update(['revoked_at' => $now]);
            $secret = bin2hex(random_bytes(32));
            $scope = ['type' => 'async_run_delegation', 'issuer_service' => $caller, 'run_id' => $request['run_id'],
                'school_id' => $schoolId, 'permissions' => $permissions, 'operations' => $request['operations']];
            $row = ActorCredential::query()->create([
                'credential_hash' => hash('sha256', $secret), 'audience' => 'ai', 'account_id' => $source->account_id,
                'session_id' => $source->session_id, 'session_revision' => $source->session_revision,
                'principal_revision' => $source->principal_revision, 'source_credential_id' => $source->id,
                'authorization' => $scope, 'expires_at' => $expires, 'created_at' => $now,
            ]);

            return ['delegation_id' => $row->id, 'actor_credential' => $secret, 'credential_type' => $scope['type'],
                'audience' => 'ai', 'school_id' => $schoolId, 'run_id' => $request['run_id'], 'account_id' => $row->account_id,
                'operations' => $scope['operations'], 'expires_at' => $expires->toIso8601ZuluString()];
        });
    }

    public function validateRunDelegation(#[SensitiveParameter] string $credential, string $audience, string $schoolId,
        string $runId, string $operation): ?array
    {
        $row = ActorCredential::query()->where('credential_hash', hash('sha256', $credential))->first();
        if ($row === null || $audience !== 'ai' || ! $this->current($row, $audience)
            || ($row->authorization['type'] ?? null) !== 'async_run_delegation'
            || ($row->authorization['run_id'] ?? null) !== $runId || $row->created_at->addSeconds(900)->lt($row->expires_at)
            || ! in_array($operation, ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide', 'ai.runs.events.read'], true)
            || ! $this->authorized($row, $schoolId, $operation)) {
            return null;
        }
        $session = LoginSession::query()->find($row->session_id);
        if ($session === null || $row->expires_at->gt($session->expires_at)) {
            return null;
        }

        return ['account_id' => $row->account_id, 'session_revision' => $row->session_revision,
            'principal_revision' => $row->principal_revision, 'expires_at' => $row->expires_at->toIso8601ZuluString(),
            'credential_type' => 'async_run_delegation', 'school_id' => $schoolId, 'run_id' => $runId, 'operation' => $operation];
    }

    public function revokeDelegation(string $id, string $schoolId, string $runId, string $caller): ?array
    {
        $row = ActorCredential::query()->whereKey($id)->where('authorization->type', 'async_run_delegation')
            ->where('authorization->issuer_service', $caller)->where('authorization->school_id', $schoolId)
            ->where('authorization->run_id', $runId)->lockForUpdate()->first();
        if ($row === null) {
            return null;
        }
        if ($row->revoked_at === null) {
            $row->forceFill(['revoked_at' => now()])->save();
        }

        return ['delegation_id' => $id, 'run_id' => $runId, 'revoked' => true, 'revoked_at' => $row->revoked_at->toIso8601ZuluString()];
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
        if ($row->source_credential_id === null) {
            if (! SchoolCredentialPolicy::allowsAudience($row->audience, $scope['permissions'])
                || $scope['operations'] !== [] || $operation !== null) {
                return false;
            }
        } elseif ($row->audience === 'ai') {
            if ($operation === null || ! in_array($operation, $scope['operations'], true)) {
                return false;
            }
            $allowedOperations = ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide'];
            if (($scope['type'] ?? null) === 'async_run_delegation') {
                $allowedOperations[] = 'ai.runs.events.read';
            }
            foreach ($scope['operations'] as $allowed) {
                if (! in_array($allowed, $allowedOperations, true)) {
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
