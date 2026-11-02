<?php

declare(strict_types=1);

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Data\IncomingInput;
use AgenToolsPlatform\Core\Common\ContractViolation;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Messenger\CandidateTests\TranscriptTextFixture;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\MessengerTranscriptServiceProvider;
use Messenger\Infrastructure\Chatom\TranscriptTextFactory;
use Messenger\Infrastructure\Chatom\TranscriptTextServiceProvider;
use Messenger\Infrastructure\Chatom\TranscriptTextSettings;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
$app = ServiceWorker::boot();
require __DIR__.'/transcript-text-fixture.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

if (DB::selectOne('SELECT session_user AS login')->login !== 'community_runtime') {
    throw new RuntimeException('Text worker requires the actual community runtime LOGIN.');
}
config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true, 'messenger.chatom.text.enabled' => true,
    'messenger.ai.url' => $input['ai_url'], 'messenger.ai.credential' => $input['ai_secret']]);

if (isset($input['owner_references'])) {
    config(['messenger.content.url' => $input['content_url'], 'messenger.content.credential' => $input['content_secret']]);
    $app->register(MessengerTranscriptServiceProvider::class);
}
$settings = TranscriptTextFixture::settings($input, $input['action'] === 'intake-crash', $input['action'] === 'lineage-crash');
$settings->pdo->killAfterSourceClosure = $input['action'] === 'invalidation-crash';
$settings->pdo->killAfterResponse = $input['action'] === 'response-crash';
$settings->pdo->sourceToCrash = isset($input['envelope']) ? 'chatom:source:'.BridgeKeys::hash([
    'space' => $input['envelope']['space'], 'source' => $input['envelope']['source'],
]) : null;
$app->instance(TranscriptTextSettings::class, $settings);
$app->register(TranscriptTextServiceProvider::class);
$app->register(MessengerChatomServiceProvider::class);
ChatomConfig::override([]);
$app->make('request')->headers->set('X-Actor-Credential', $input['credential']);

try {
    $result = resolve(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
        if (str_starts_with($input['action'], 'intake') || str_starts_with($input['action'], 'invalidation') || $input['action'] === 'lineage-crash') {
            $exit = Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.$input['school'], '--limit' => 100]);

            $table = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');

            return ['exit' => $exit, 'login' => DB::selectOne('SELECT session_user AS login')->login,
                'delivery' => DB::table($table)->where('consumer_key', 'agentools.chatom.input')
                    ->get(['status', 'last_error_code', 'last_error_summary'])->toArray(), 'relay' => Artisan::output()];
        }
        $envelope = IncomingInput::fromArray($input['envelope']);
        $runtime = resolve(TranscriptTextFactory::class)->input($envelope);
        $key = $runtime->text->advance($envelope);

        if ($input['action'] === 'response') {
            return ['key' => $key];
        }

        if ($input['action'] === 'send-crash') {
            DB::listen(static function (QueryExecuted $query): void {
                if (str_starts_with(strtolower(ltrim($query->sql)), 'insert') && str_contains($query->sql, 'chatom_messages')
                    && in_array('agentools', $query->bindings, true)) {
                    DB::connection()->afterCommit(static function (): never {
                        exit(82);
                    });
                }
            });
        }
        $context = ($runtime->context)('chatom.delivery');
        $claim = $runtime->deliveries->claim($context, $key, resolve(TranscriptTextSettings::class)->leaseSeconds * 1000);

        if ($claim !== null) {
            $runtime->owner->deliver($context, $claim, resolve(OutgoingDelivery::class));
        }

        return ['key' => $key, 'claimed' => $claim !== null, 'login' => DB::selectOne('SELECT session_user AS login')->login];
    });
} catch (Throwable $failure) {
    fwrite(STDERR, json_encode(['failure' => $failure::class, 'file' => $failure->getFile(), 'line' => $failure->getLine(),
        'code' => $failure instanceof ContractViolation ? $failure->errorCode->value : null,
        'trace' => array_map(static fn (array $frame): array => array_intersect_key($frame,
            array_flip(['class', 'function', 'file', 'line'])), array_slice($failure->getTrace(), 0, 8))], JSON_THROW_ON_ERROR));
    exit(1);
}
echo json_encode($result, JSON_THROW_ON_ERROR);
