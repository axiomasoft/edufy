<?php

declare(strict_types=1);

namespace Identity\Application\Sessions;

use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

/** A merged, blocked, deleted, revoked or expired session does not authenticate. An actor id is never a principal. */
final class IdentitySessionGate
{
    public function open(User $user, string $sessionId, int $lifetimeMinutes): ?LoginSession
    {
        if (! $this->accountCanAuthenticate($user)) {
            return null;
        }

        return DB::transaction(function () use ($user, $sessionId, $lifetimeMinutes): LoginSession {
            $existing = LoginSession::query()->whereKey($sessionId)->first();
            if ($existing instanceof LoginSession) {
                DB::table('idt_actor_credentials')->where('session_id', $sessionId)->whereNull('revoked_at')->update([
                    'revoked_at' => now(),
                ]);
                $existing->forceFill([
                    'account_id' => $user->id,
                    'audience' => IdentityAudience::NAME,
                    'revision' => $existing->revision + 1,
                    'expires_at' => now()->addMinutes($lifetimeMinutes),
                    'revoked_at' => null,
                ])->save();

                return $existing->refresh();
            }

            return LoginSession::query()->create([
                'id' => $sessionId,
                'account_id' => $user->id,
                'audience' => IdentityAudience::NAME,
                'revision' => 1,
                'expires_at' => now()->addMinutes($lifetimeMinutes),
                'revoked_at' => null,
            ]);
        });
    }

    public function current(string $sessionId, string $accountId): ?LoginSession
    {
        $session = LoginSession::query()->whereKey($sessionId)->first();
        if ($session === null || $session->account_id !== $accountId || $session->audience !== IdentityAudience::NAME) {
            return null;
        }
        if ($session->revoked_at !== null || $session->expires_at->lessThanOrEqualTo(now())) {
            return null;
        }
        $user = User::query()->find($accountId);

        return $user !== null && $this->accountCanAuthenticate($user) ? $session : null;
    }

    public function revoke(string $sessionId): void
    {
        $session = LoginSession::query()->whereKey($sessionId)->first();
        if ($session === null) {
            return;
        }
        $session->forceFill([
            'revoked_at' => now(),
            'revision' => $session->revision + 1,
        ])->save();
    }

    public function revokeAccount(string $accountId): void
    {
        DB::table('idt_login_sessions')->where('account_id', $accountId)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revision' => DB::raw('revision + 1'),
            'updated_at' => now(),
        ]);
        DB::table('idt_actor_credentials')->where('account_id', $accountId)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
        ]);
    }

    public function accountCanAuthenticate(User $user): bool
    {
        return $user->merged_into_id === null
            && $user->blocked_at === null
            && $user->deleted_at === null;
    }
}
