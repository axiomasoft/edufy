<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Holding\ReleaseHeldMessage;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
$app = ServiceWorker::boot();
if (DB::selectOne('SELECT session_user AS login')->login !== 'community_runtime') {
    throw new RuntimeException('Release worker requires the canonical community runtime LOGIN.');
}
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true]);
$app->register(MessengerChatomServiceProvider::class);
ChatomConfig::override([]);
$app->make('request')->headers->set('X-Actor-Credential', $input['credential']);
if (isset($input['send'])) {
    DB::select("SELECT set_config('application_name',?,false)", [$input['worker_name']]);
    $result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
        $message = app(MessengerPort::class)->send(new MessengerChannelRef($input['send']['channel']),
            $input['send']['sender'], $input['send']['body'], clientMessageId: $input['send']['key']);

        return ['message' => $message->ref, 'login' => DB::selectOne('SELECT session_user AS login')->login,
            'backend' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid];
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit(0);
}
if ($input['publish_messenger_events'] ?? false) {
    $published = app(Relay::class)->publishPending();
    if ($input['crash_after_publish'] ?? false) {
        exit(74);
    }
    echo json_encode(['published' => $published, 'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($input['crash_after_commit'] ?? false) {
    HeldMessage::updated(static function (): void {
        DB::connection()->afterCommit(static function (): never {
            exit(73);
        });
    });
}
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    $held = app(ReleaseHeldMessage::class)->execute(HeldMessage::query()->findOrFail($input['held']));

    return ['held' => $held->id, 'status' => $held->status->value, 'message' => $held->released_message_ref,
        'reviewer' => $held->released_by, 'login' => DB::selectOne('SELECT session_user AS login')->login,
        'backend' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
