<?php

declare(strict_types=1);

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenToolsPlatform\Core\Common\ContractViolation;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Messenger\CandidateTests\TranscriptFaultPdo;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\TranscriptCleanup;
use Messenger\Infrastructure\Chatom\TranscriptCleanupAuthority;
use Messenger\Infrastructure\Chatom\TranscriptCleanupJobs;
use Messenger\Infrastructure\Chatom\TranscriptCleanupServiceProvider;
use Messenger\Infrastructure\Clients\Platform\HttpTranscriptCleanupGrantReader;

require dirname(__DIR__, 5).'/apps/community/vendor/autoload.php';
ServiceWorker::boot();
require __DIR__.'/transcript-text-fixture.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true, 'messenger.chatom.cleanup.enabled' => true]);
    $connection = config('database.connections.pgsql');
    $pdo = new TranscriptFaultPdo(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
        $connection['username'], $connection['password'], $input['schema']);
    $pdo->killAfterCleanup = ($input['crash'] ?? false) === true;
    $platform = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
        new OwnerEndpoint('community', 'platform', $input['platform_url'], $input['platform_secret'], true));
    $reader = new HttpTranscriptCleanupGrantReader(resolve(TenantContext::class), $platform);
    $authority = new TranscriptCleanupAuthority(resolve(TenantContext::class), $reader, $input['school'],
        $input['grant']['id'], $input['grant']['token'], $input['grant']['job_hash']);
    $cleanup = new TranscriptCleanup($pdo, $input['schema'], $input['root'], 'synthetic.local-p10', $authority);
    $expected = SourceInvalidation::fromArray($input['envelope']);
    app()->instance(TranscriptCleanupJobs::class, new TranscriptCleanupJobs(static function (SourceInvalidation $intent) use ($cleanup, $expected): TranscriptCleanup {
        if ($intent->key() !== $expected->key() || $intent->hash() !== $expected->hash()) {
            throw new BridgeFailure('OWNER_CLEANUP_UNAVAILABLE');
        }

        return $cleanup;
    }));
    app()->register(TranscriptCleanupServiceProvider::class);
    app()->register(MessengerChatomServiceProvider::class);
    ChatomConfig::override([]);
    $result = resolve(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($expected, $authority, $input): array {
        $authority->current(); // A revoked execution credential cannot even start the bounded owner attempt.
        Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.$input['school'], '--limit' => 100]);
        $table = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
        $row = DB::table($table)->where('consumer_key', SourceLifecycle::DELIVERY)
            ->where('destination_key', $expected->key())->sole();

        return ['receipt' => $row->status === 'succeeded' ? 'ack:'.$expected->key() : null,
            'pending' => $row->status !== 'succeeded', 'status' => $row->status];
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);

} catch (Throwable $failure) {
    fwrite(STDERR, json_encode(['failure' => $failure::class, 'file' => $failure->getFile(), 'line' => $failure->getLine(),
        'code' => $failure instanceof ContractViolation ? $failure->errorCode->value : null], JSON_THROW_ON_ERROR));
    exit(1);
}
