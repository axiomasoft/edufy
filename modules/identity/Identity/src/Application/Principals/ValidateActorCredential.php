<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Identity\Application\Sessions\IdentityAudience;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;

/**
 * Online check of an opaque actor credential.
 * A trusted actor id is not accepted. The answer has no PII and is not cached.
 *
 * @return array{account_id: string, session_revision: int, principal_revision: int, expires_at: string}|null
 */
final class ValidateActorCredential
{
    public function execute(string $secret, string $audience): ?array
    {
        if ($secret === '' || $audience === '') {
            return null;
        }
        $row = ActorCredential::query()->where('credential_hash', hash('sha256', $secret))->first();
        if (! $row instanceof ActorCredential || ! hash_equals($row->credential_hash, hash('sha256', $secret))) {
            return null;
        }
        if ($row->audience !== $audience || $row->revoked_at !== null || $row->expires_at->lessThanOrEqualTo(now())) {
            return null;
        }
        $session = LoginSession::query()->whereKey($row->session_id)->first();
        if ($session === null || $session->account_id !== $row->account_id || $session->audience !== IdentityAudience::NAME
            || $session->revoked_at !== null || $session->expires_at->lessThanOrEqualTo(now()) || $session->revision !== $row->session_revision) {
            return null;
        }
        $user = User::query()->find($row->account_id);
        if ($user === null || $user->merged_into_id !== null || $user->blocked_at !== null || $user->deleted_at !== null) {
            return null;
        }
        if ($user->principal_revision !== $row->principal_revision) {
            return null;
        }

        return [
            'account_id' => $user->id,
            'session_revision' => $session->revision,
            'principal_revision' => $user->principal_revision,
            'expires_at' => $row->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
