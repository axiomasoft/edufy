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
    public function __construct(private SchoolCredentialPolicy $school) {}

    /** @return array{actor_credential: string, expires_at: string}|null */
    public function execute(LoginSession $session, string $audience, ?string $schoolId = null, ?array $permissions = null): ?array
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
        $principalRevision = $user->principal_revision;
        $authorization = null;
        if ($schoolId !== null || $permissions !== null) {
            // Only source provenance is issuable. No School-to-AI mapping exists yet.
            if ($audience !== 'school' || $schoolId === null || ! $this->school->allows($user->id, $schoolId, $permissions)) {
                return null;
            }
            $authorization = ['school_id' => $schoolId, 'permissions' => $permissions, 'operations' => []];
        }
        // Permission IO may have outlived or invalidated the authenticated session.
        $current = LoginSession::query()->find($session->id);
        $user->refresh();
        if ($current === null || $current->account_id !== $user->id || $current->audience !== IdentityAudience::NAME
            || $current->revision !== $session->revision || $current->revoked_at !== null || $current->expires_at->lessThanOrEqualTo(now())
            || $user->principal_revision !== $principalRevision
            || $user->merged_into_id !== null || $user->blocked_at !== null || $user->deleted_at !== null) {
            return null;
        }
        $session = $current;

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = now()->addSeconds(IdentityAudience::CREDENTIAL_TTL_SECONDS)->min($session->expires_at);
        ActorCredential::query()->create([
            'credential_hash' => hash('sha256', $secret),
            'audience' => $audience,
            'account_id' => $user->id,
            'session_id' => $session->id,
            'session_revision' => $session->revision,
            'principal_revision' => $user->principal_revision,
            'authorization' => $authorization,
            'expires_at' => $expiresAt,
            'created_at' => now(),
        ]);

        return [
            'actor_credential' => $secret,
            'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
