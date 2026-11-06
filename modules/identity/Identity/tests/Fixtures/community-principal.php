<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'new') {
    $password = bin2hex(random_bytes(24));
    $user = User::factory()->create(['password' => Hash::make($password)]);
    $result = ['account' => $user->id, 'email' => $user->email, 'password' => $password];
} else {
    $user = User::query()->findOrFail($input['account']);
    $result = match ($input['action']) {
        'revoke' => ['changed' => app(IdentitySessionGate::class)->revokeAccount($user->id)],
        'principal_revision' => ['changed' => $user->forceFill(['principal_revision' => $user->principal_revision + 1])->save()],
        'session_revision' => ['changed' => LoginSession::query()->where('account_id', $user->id)->increment('revision')],
        'credential_expired' => ['changed' => ActorCredential::query()->where('account_id', $user->id)->update(['expires_at' => now()->subSecond()])],
        'session_expired' => ['changed' => LoginSession::query()->where('account_id', $user->id)->update(['expires_at' => now()->subSecond()])],
        'proofs' => ['credentials' => ActorCredential::query()->where('account_id', $user->id)->get()->map(fn ($row) => [
            'hash' => $row->credential_hash, 'audience' => $row->audience, 'session_id' => $row->session_id,
            'authorization' => $row->authorization, 'revoked_at' => $row->revoked_at])->all(),
            'sessions' => LoginSession::query()->where('account_id', $user->id)->get(['id', 'revision', 'revoked_at'])->toArray()],
        'blocked' => ['changed' => $user->forceFill(['blocked_at' => now()])->save()],
        // Restore only synthetic fixture state after a current-principal negative case.
        'unblock' => ['changed' => $user->forceFill(['blocked_at' => null])->save()],
        'inspect' => ['credentials' => ActorCredential::query()->where('account_id', $user->id)
            ->get(['audience', 'session_revision', 'principal_revision', 'authorization'])->toArray()],
        default => throw new RuntimeException('Unknown Community principal fixture action.'),
    };
}
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
