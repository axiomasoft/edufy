<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\WireKernel;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    $user = User::query()->findOrFail($input['actor']);
    if ($input['action'] === 'revoke') {
        return ['revoked' => LoginSession::query()->where('account_id', $user->id)->update(['revoked_at' => now()])];
    }
    $user->forceFill(['birth_date' => now()->subYears(12)->toDateString()])->save();
    $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
    app()->instance('identity.wire.session', ['id' => $session->id, 'account_id' => $user->id]);
    $secret = bin2hex(random_bytes(24));
    config(['identity.wire.credentials' => [['caller' => 'ai', 'sha256' => hash('sha256', $secret), 'testing' => true,
        'operations' => ['identity.principals.exchange']]]]);
    $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
        ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.exchange']);
    $credentials = [];
    foreach (['ai', 'school'] as $audience) {
        $reply = app(WireKernel::class)->handle('POST', '/internal/v1/principals/exchange', ['authorization' => 'Bearer '.$secret],
            json_encode($context->envelope(['audience' => $audience], false), JSON_THROW_ON_ERROR));
        if ($reply->status !== 200) {
            throw new RuntimeException('Existing session exchange refused the fixture.');
        }
        $body = json_decode(json_encode($reply->body, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $credentials[$audience] = $body['data']['result']['actor_credential'];
    }

    return $credentials;
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
