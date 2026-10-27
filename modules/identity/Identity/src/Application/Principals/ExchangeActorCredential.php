<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Identity\Application\Sessions\IdentityAudience;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;

/** Issues one opaque actor credential for a single audience. The secret is not stored. */
final class ExchangeActorCredential
{
    /** @return array{actor_credential: string, expires_at: string}|null */
    public function execute(LoginSession $session, string $audience): ?array
    {
        if ($session->audience !== IdentityAudience::NAME || $audience === '' || strlen($audience) > 255) {
            return null;
        }
        $user = User::query()->find($session->account_id);
        if ($user === null || $user->merged_into_id !== null || $user->blocked_at !== null || $user->deleted_at !== null) {
            return null;
        }
        if ($session->revoked_at !== null || $session->expires_at->lessThanOrEqualTo(now())) {
            return null;
        }

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = now()->addSeconds(IdentityAudience::CREDENTIAL_TTL_SECONDS)->min($session->expires_at);
        ActorCredential::query()->create([
            'credential_hash' => hash('sha256', $secret),
            'audience' => $audience,
            'account_id' => $user->id,
            'session_id' => $session->id,
            'session_revision' => $session->revision,
            'principal_revision' => $user->principal_revision,
            'expires_at' => $expiresAt,
            'created_at' => now(),
        ]);

        return [
            'actor_credential' => $secret,
            'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
