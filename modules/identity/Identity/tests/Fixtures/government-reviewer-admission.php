<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\ServiceProvider;

$root = dirname(__DIR__, 5);
require_once $root.'/apps/identity/vendor/autoload.php';

/**
 * Web group only, ahead of StartSession. assertSafe still sees session.driver=array at boot;
 * /identity/* then persists cookies inside the run storage. Holders is not in this group.
 */
final class ReviewerRelayFileSession
{
    public function handle(Request $request, Closure $next): mixed
    {
        $root = TestResourceGuard::storageRoot();
        if (app()->environment() !== 'testing' || storage_path() !== $root) {
            throw new RuntimeException('Interactive fixture requires guarded run storage.');
        }
        $path = $root.'/framework/reviewer-sessions';
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
        config()->set(['session.driver' => 'file', 'session.files' => $path, 'session.block_store' => 'database']);

        return $next($request);
    }
}

/** Owning HTTP fixture: persist cookies across real requests only inside the canonical run's guarded storage. */
final class ReviewerRelayHttpFixtureProvider extends ServiceProvider
{
    public function boot(): void
    {
        $kernel = $this->app->make(Kernel::class);
        if (! method_exists($kernel, 'prependMiddlewareToGroup')) {
            throw new RuntimeException('HTTP kernel cannot prepend the reviewer file-session middleware.');
        }
        $kernel->prependMiddlewareToGroup('web', ReviewerRelayFileSession::class);
    }
}

if (getenv('EDUFY_REVIEWER_RELAY_HTTP') === '1') {
    return [...require $root.'/apps/identity/bootstrap/providers.php', ReviewerRelayHttpFixtureProvider::class];
}
require $root.'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$user = ($input['action'] ?? '') === 'new' ? User::factory()->create() : User::withTrashed()->findOrFail($input['account']);
$result = ['login' => DB::selectOne('SELECT session_user AS login')->login];
switch ($input['action'] ?? 'setup') {
    case 'setup':
    case 'new':
        $password = bin2hex(random_bytes(24));
        $user->forceFill(['password' => Hash::make($password), 'is_platform_admin' => true])->save();
        $result += ['account' => $user->id, 'email' => $user->email, 'password' => $password];
        break;
    case 'issue':
        // Negative probes only. The interactive positive never uses this session/issuance shortcut.
        $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
        $g = app(ExchangeActorCredential::class)->execute($session, 'government');
        $f = app(ExchangeActorCredential::class)->execute($session, 'files');
        $result += ['g' => $g['actor_credential'], 'f' => $f['actor_credential'], 'session' => $session->id];
        break;
    case 'admin_loss':
        $user->forceFill(['is_platform_admin' => false])->save();
        break;
    case 'revision':
        $user->forceFill(['principal_revision' => $user->principal_revision + 1])->save();
        break;
    case 'credential_revoke':
        DB::table('idt_actor_credentials')->where('account_id', $user->id)->update(['revoked_at' => now()]);
        break;
    case 'short_credential':
        $expiry = now()->addSeconds((int) ($input['ttl'] ?? 2))->startOfSecond();
        DB::table('idt_actor_credentials')->where('account_id', $user->id)->update(['expires_at' => $expiry]);
        $result['expires_at'] = $expiry->getTimestamp();
        break;
    case 'revoke':
        app(IdentitySessionGate::class)->revokeAccount($user->id);
        break;
    case 'blocked':
        $user->forceFill(['blocked_at' => now()])->save();
        break;
    case 'merged':
        $user->forceFill(['merged_into_id' => $input['target'], 'merged_at' => now()])->save();
        break;
    case 'deleted':
        $user->delete();
        break;
    case 'expire':
        DB::table('idt_login_sessions')->where('account_id', $user->id)->update(['expires_at' => now()->subMinute()]);
        break;
    case 'inspect':
        $references = [];
        $sessionIds = [];
        foreach (glob(storage_path('framework/reviewer-sessions/*')) ?: [] as $file) {
            $browser = unserialize(file_get_contents($file), ['allowed_classes' => false]);
            if (($browser['identity_account_id'] ?? null) !== $user->id
                || (isset($input['operation_id']) && ! isset($browser['government_reviewer_references'][$input['operation_id']]))) {
                continue;
            }
            $sessionIds[] = basename($file);
            foreach ($browser['government_reviewer_references'] ?? [] as $id => $reference) {
                $references[$id] = $reference;
            }
        }
        $result += ['credentials' => DB::table('idt_actor_credentials')->where('account_id', $user->id)->whereIn('session_id', $sessionIds)->get()->toArray(),
            'sessions' => DB::table('idt_login_sessions')->where('account_id', $user->id)->whereIn('id', $sessionIds)->get()->toArray(),
            'references' => $references];
        break;
    default:
        throw new RuntimeException('Unknown owning fixture action.');
}
echo json_encode($result, JSON_THROW_ON_ERROR);
