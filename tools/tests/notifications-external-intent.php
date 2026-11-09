<?php

declare(strict_types=1);
$root = dirname(__DIR__, 2);
require $root.'/apps/notifications/vendor/autoload.php';
use Edufy\Testing\TestResourceGuard;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\ExternalIntentMachine;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Domain\Models\NotificationExternalIntent;

foreach (['DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => TestResourceGuard::databaseName(), 'DB_SCHEMA' => 'notifications', 'DB_USERNAME' => 'notifications_runtime', 'DB_PASSWORD' => getenv('EDUFY_DB_PASSWORD_NOTIFICATIONS_RUNTIME'), 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='] as $k => $v) {
    putenv($k.'='.$v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
$app = require $root.'/apps/notifications/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('database.connections.pgsql.search_path', 'notifications');
DB::purge('pgsql');
$marker = DB::selectOne("SELECT shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()")->marker;
if ($marker !== 'edufy-test-run:'.TestResourceGuard::runId()) {
    throw new RuntimeException('Wrong test marker');
}
final class ProbeContacts implements ContactDirectory
{
    public array $requests = [];

    public mixed $callback = null;

    public function resolve(array $accountIds, string $purpose): array
    {
        $this->requests[] = $accountIds;
        if ($this->callback) {
            $cb = $this->callback;
            $this->callback = null;
            $cb();
        }

        return ['contacts' => array_map(fn ($id) => ['account_id' => $id, 'canonical_account_id' => $id, 'channel' => 'in_app', 'disposition' => 'active', 'revision' => 1], $accountIds), 'refusals' => []];
    }
}
final class ProbeProvider implements ExternalDeliveryProvider
{
    public array $calls = [];

    public mixed $callback = null;

    public function submit(string $idempotencyKey, string $canonicalAccountId): string
    {
        $this->calls[] = [$idempotencyKey, $canonicalAccountId];
        if ($this->callback) {
            $cb = $this->callback;
            $this->callback = null;
            $cb();
        }

        return 'accepted';
    }

    public function status(string $idempotencyKey): string
    {
        return 'absent';
    }
}
$contacts = new ProbeContacts;
$provider = new ProbeProvider;
$app->instance(ContactDirectory::class, $contacts);
$app->instance(ExternalDeliveryProvider::class, $provider);
config()->set('notifications.wire.credentials', [['caller' => 'school', 'sha256' => hash('sha256', 'codex-review-bearer-1234567890abcdefgh'), 'operations' => ['notifications.intents.submit', 'notifications.intents.status'], 'testing' => true]]);
$app->forgetInstance(WireKernel::class);
$app->forgetInstance(CredentialStore::class);
$app->forgetInstance(ExternalIntentMachine::class);
function submitProbe(array $ids, string $key, bool $sensitive = false, bool $allowed = true, ?string $ref = null): string
{
    $body = ['operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null, 'scope' => ['type' => 'school', 'owner' => 'school', 'id' => '33333333-3333-7333-8333-333333333333', 'purpose' => 'intents.submit'], 'reason' => null, 'payload' => ['category' => 'crisis', 'audience_ref' => $ref ?? 'codex-'.$key, 'visibility_revision' => 1, 'purpose' => 'crisis', 'purpose_version' => 1, 'recipient_ids' => $ids, 'delivery_key' => $key, 'sensitive' => $sensitive, 'authorization_allowed' => $allowed]];
    $r = app(WireKernel::class)->handle('POST', '/internal/v1/intents/submit', ['authorization' => 'Bearer codex-review-bearer-1234567890abcdefgh'], json_encode($body));
    if ($r->status !== 202) {
        throw new RuntimeException(json_encode($r->body));
    }
    $data = (array) $r->body['data'];
    $result = (array) $data['result'];

    return $result['intent_id'];
}
if (($argv[1] ?? '') === 'peer') {
    echo 'peer_connection='.DB::selectOne('SELECT pg_backend_pid() AS pid')->pid."\n";
    app(ExternalIntentMachine::class)->relay();
    exit(0);
}
$out = [];
$a = (string) Str::uuid7();
$b = (string) Str::uuid7();
$suffix = Str::random(8);
$id = submitProbe([$a, $b], 'codex-multi-'.$suffix);
app(ExternalIntentMachine::class)->relay();
$out['multiple_recipients'] = ['expected_calls' => 2, 'actual_calls' => count($provider->calls), 'resolved_ids' => $contacts->requests, 'state' => NotificationExternalIntent::find($id)->state, 'recipient_ids' => [$a, $b]];
$provider->calls = [];
$contacts->requests = [];
$id = submitProbe([$a], 'codex-revoke-'.$suffix, true);
$contacts->callback = function () use ($suffix): void {
    submitProbe([], 'codex-revoke-'.$suffix.'-deny', true, false, 'codex-codex-revoke-'.$suffix);
};
app(ExternalIntentMachine::class)->relay();
$out['revoke_during_resolve'] = ['expected_provider_calls' => 0, 'actual_calls' => count($provider->calls), 'state' => NotificationExternalIntent::find($id)->state];
$provider->calls = [];
$contacts->requests = [];
$id = submitProbe([$a], 'codex-inflight-'.$suffix);
$provider->callback = function (): void {
    $p = proc_open([PHP_BINARY, __FILE__, 'peer'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $exit = proc_close($p);
    if ($exit !== 0) {
        throw new RuntimeException($stderr);
    }echo $stdout;
};
$parent = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
app(ExternalIntentMachine::class)->relay();
$firstState = NotificationExternalIntent::find($id)->state;
app(ExternalIntentMachine::class)->relay();
$out['concurrent_relay'] = ['parent_connection' => $parent, 'expected_submits' => 1, 'actual_submits' => count($provider->calls), 'state_after_accept' => $firstState, 'final_state' => NotificationExternalIntent::find($id)->state, 'provider_keys' => array_column($provider->calls, 0)];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
exit($out['multiple_recipients']['actual_calls'] === 2 && $out['multiple_recipients']['state'] === 'confirmed' && $out['revoke_during_resolve']['actual_calls'] === 0 && $out['revoke_during_resolve']['state'] === 'failed' && $out['concurrent_relay']['actual_submits'] === 1 && $out['concurrent_relay']['state_after_accept'] === 'confirmed' ? 0 : 1);
