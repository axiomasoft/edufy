<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);

if (! in_array($input['account'], $accounts, true)) {
    throw new RuntimeException('Only this run\'s canonical synthetic accounts are allowed.');
}
$user = User::withTrashed()->findOrFail($input['account']);
$action = $input['action'];

if ($action === 'transcript_consent') {
    $type = $input['type'] ?? 'personal_data';

    if (! in_array($user->id, array_slice($accounts, 3, 2), true)
        || ! in_array($input['school'], ['01920000-0000-7000-8000-000000000011', '01920000-0000-7000-8000-000000000012'], true)
        || ! is_bool($input['granted']) || ! in_array($type, ['personal_data', 'ai_parent_summary'], true)) {
        throw new RuntimeException('Only this run\'s synthetic student consent stimuli are allowed.');
    }
    // Synthetic owner-store stimulus. This does not qualify the legal consent-writing workflow.
    $consent = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), static fn () => Consent::query()->create([
        'parent_id' => $accounts[5], 'student_id' => $user->id, 'school_id' => $input['school'],
        'type' => $type, 'scope_type' => null, 'scope_id' => null,
        'policy_version' => 'synthetic.chatom.v1', 'granted' => $input['granted'], 'granted_at' => now(),
    ]));
    echo json_encode(['consent_id' => $consent->id, 'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} elseif ($action === 'class_student_age') {
    if (! in_array($user->id, array_slice($accounts, 3, 2), true)) {
        throw new RuntimeException('Only this run\'s synthetic class students are allowed.');
    }
    $birth = match ($input['band']) {
        'minor' => '2012-05-17',
        'adult' => '2000-05-17',
        default => throw new RuntimeException('Unknown synthetic class age band.'),
    };
    $user->forceFill(['birth_date' => $birth])->save();
    echo json_encode(['changed' => true, 'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} elseif ($action === 'prepare_family') {
    if (! in_array($input['student'], $accounts, true) || ! in_array($input['other_student'], $accounts, true)) {
        throw new RuntimeException('Only synthetic child accounts are allowed.');
    }
    User::query()->whereIn('id', [$input['student'], $input['other_student']])->update(['birth_date' => '2012-05-17']);
    $link = ParentLink::query()->firstOrCreate(['parent_id' => $user->id, 'student_id' => $input['student']],
        ['relation' => 'parent', 'consent_given' => true, 'consent_at' => now(), 'is_primary' => true]);
    echo json_encode(['link_id' => $link->id, 'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} elseif ($action === 'revoke_parent_link') {
    echo json_encode(['changed' => ParentLink::query()->where('parent_id', $user->id)->whereKey($input['link_id'])->delete(),
        'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} elseif ($action === 'issue') {
    $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);

    if ($session === null) {
        throw new RuntimeException('The synthetic account cannot authenticate.');
    }
    $issued = app(ExchangeActorCredential::class)->execute($session, $input['audience'] ?? 'community');

    if ($issued === null) {
        throw new RuntimeException('The synthetic owner session could not issue a credential.');
    }
    $credential = ActorCredential::query()->where('credential_hash', hash('sha256', $issued['actor_credential']))->firstOrFail();
    echo json_encode($issued + ['session_id' => $session->id, 'credential_id' => $credential->id,
        'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} else {
    // State changes are test stimuli in the actual owning store, not lifecycle workflow acceptance.
    $changed = match ($action) {
        'credential_revoke' => ActorCredential::query()->where('account_id', $user->id)->whereKey($input['credential_id'])->update(['revoked_at' => now()]),
        'credential_expire' => ActorCredential::query()->where('account_id', $user->id)->whereKey($input['credential_id'])->update(['expires_at' => now()->subSecond()]),
        'session_revoke' => LoginSession::query()->where('account_id', $user->id)->whereKey($input['session_id'])->update(['revoked_at' => now()]),
        'session_expire' => LoginSession::query()->where('account_id', $user->id)->whereKey($input['session_id'])->update(['expires_at' => now()->subSecond()]),
        'session_revision' => LoginSession::query()->where('account_id', $user->id)->whereKey($input['session_id'])->increment('revision'),
        'principal_revision' => $user->increment('principal_revision'),
        'account_block' => $user->forceFill(['blocked_at' => now()])->save(),
        'account_erase' => $user->forceFill(['deleted_at' => now()])->save(),
        'account_merge' => $user->forceFill(['merged_into_id' => $accounts[1], 'merged_at' => now()])->save(),
        'restore_account' => $user->forceFill(['blocked_at' => null, 'deleted_at' => null])->save(),
        default => throw new RuntimeException('Unknown synthetic Identity stimulus.'),
    };
    echo json_encode(['changed' => (bool) $changed, 'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
}
