<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\OutboxServiceProvider;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Outbox\Relay;
use Edufy\Runtime\ServiceIdentity;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Infrastructure\Settings\PolicySnapshotSettings;
use Symfony\Component\Process\Process;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

beforeEach(function (): void {
    $this->owners = new OwnerApplications;
    $this->school = (string) Str::uuid7();
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('platform');
});

afterEach(function (): void {
    $this->owners?->stop();
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

it('S4: a Platform mutation reaches two service runtime relays and inboxes, with keyset invalidation and duplicate suppression', function (): void {
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 0, ['privacy.att_retention_days' => 30], []);
    $store->remember('school', $this->school, 0, ['moderation.unrelated_key' => true], []);
    $identity = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/policy-snapshot.php',
        ['action' => 'seed', 'school' => $this->school]);
    expect($identity['login'])->toBe('identity_runtime')->and($identity['platform_class_loaded'])->toBeFalse();

    $legacy = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'pin_legacy']);
    expect($legacy['published'])->toBe(1)
        ->and(array_column(OwnerRuntimeFixture::deliveries($legacy['legacy_event_id']), 'consumer_key'))->toBe(['platform.policy_snapshot_invalidator']);

    $producer = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php',
        ['action' => 'change', 'key' => 'privacy.att_retention_days', 'value' => 1000]);
    expect($producer['login'])->toBe('platform_runtime')->and($producer['transaction_level'])->toBe(0)
        ->and($producer['published'])->toBe(1)->and($producer['events'])->toHaveCount(1)
        ->and($producer['snapshot']['values']['privacy.att_retention_days'])->toBe(1000);
    $event = $producer['events'][0];
    expect((int) $event['schema_version'])->toBe(2);
    $revision = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR)['revision'];
    expect(array_column(OwnerRuntimeFixture::deliveries($event['id']), 'consumer_key'))->toBe([
        'ai.policy_snapshot_invalidator', 'commerce.policy_snapshot_invalidator', 'community.policy_snapshot_invalidator',
        'content.policy_snapshot_invalidator', 'government.policy_snapshot_invalidator', 'identity.policy_snapshot_invalidator',
        'moderation.policy_snapshot_invalidator', 'notifications.policy_snapshot_invalidator', 'school.policy_snapshot_invalidator',
    ]);

    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('moderation_runtime')
        ->and(app(EventRegistry::class)->definition(PolicySnapshotInvalidator::EVENT_NAME, PolicySnapshotInvalidator::EVENT_VERSION)['subscribers'])->toBe(['moderation.policy_snapshot_invalidator'])
        ->and(app(Relay::class)->sweep())->toBe(1)
        ->and((int) $store->lastKnown('platform', null)->stale_revision)->toBe($revision)
        ->and($store->fresh('school', $this->school))->not->toBeNull();
    $identity = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/policy-snapshot.php',
        ['action' => 'consume', 'school' => $this->school]);
    expect($identity['consumed'])->toBe(1)->and((int) $identity['snapshot']['stale_revision'])->toBe($revision)
        ->and($identity['unrelated']['stale_revision'])->toBeNull()->and($identity['inbox'])->toHaveCount(1)
        ->and($identity['inbox'][0]['consumer_key'])->toBe('identity.policy_snapshot_invalidator');
    $inbox = DB::table('carrier_inbox')->where('event_id', $event['id'])->sole();
    expect($inbox->consumer_key)->toBe('moderation.policy_snapshot_invalidator');

    // Named transport replay after a committed effect. Retain both inboxes; reset only these two completed deliveries.
    expect(OwnerRuntimeFixture::replayDeliveries($event['id'],
        ['identity.policy_snapshot_invalidator', 'moderation.policy_snapshot_invalidator']))->toBe(2);
    // A visible sentinel makes this an inbox proof: even monotonic markStale would change these old-version rows.
    DB::table('carrier_policy_snapshot')->where('scope_type', 'platform')->update(['stale_revision' => null]);
    $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/policy-snapshot.php',
        ['action' => 'clear_stale', 'school' => $this->school]);
    expect(app(Relay::class)->sweep())->toBe(1)->and($store->lastKnown('platform', null)->stale_revision)->toBeNull()
        ->and(DB::table('carrier_inbox')->where('event_id', $event['id'])->sole()->id)->toBe($inbox->id);
    $duplicate = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/policy-snapshot.php',
        ['action' => 'consume', 'school' => $this->school]);
    expect($duplicate['consumed'])->toBe(1)->and($duplicate['snapshot']['stale_revision'])->toBeNull()
        ->and($duplicate['inbox'])->toBe($identity['inbox']);
    $deliveries = array_column(OwnerRuntimeFixture::deliveries($event['id']), 'state', 'consumer_key');
    expect($deliveries['identity.policy_snapshot_invalidator'])->toBe('completed')
        ->and($deliveries['moderation.policy_snapshot_invalidator'])->toBe('completed');

    $reappend = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php',
        ['action' => 'relay', 'event_id' => $event['id']]);
    expect($reappend['published'])->toBe(1)->and(OwnerRuntimeFixture::deliveries($event['id']))->toHaveCount(9)
        ->and(app(Relay::class)->sweep())->toBe(0);
    expect(OwnerRuntimeFixture::catalogRecipients('platform', PolicySnapshotInvalidator::EVENT_NAME, 1))->toBe(['platform.policy_snapshot_invalidator'])
        ->and(array_column(OwnerRuntimeFixture::deliveries($legacy['legacy_event_id']), 'state'))->toBe(['pending']);
});

it('T1: resolve a then b pulls the union of keys from the real Platform owner and retains both values', function (): void {
    $seed = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
    $secret = bin2hex(random_bytes(24));
    $url = $this->owners->serve('platform', [['caller' => 'moderation', 'sha256' => hash('sha256', $secret),
        'operations' => ['platform.settings.snapshot_v2'], 'testing' => true]]);
    config(['wire.platform' => ['url' => $url, 'secret' => $secret]]);
    expect(app()->bound(ContractCatalog::class))->toBeTrue();
    // Diagnose the real owner boundary before S6 deliberately hides the underlying wire failure. This read never
    // populates the local carrier; both resolve calls below must still perform their own actual snapshot pulls.
    $probe = (new WireClient(app(ContractCatalog::class), new OwnerEndpoint('moderation', 'platform', $url, $secret, testing: true)))
        ->call('platform.settings.snapshot_v2', ['keys' => ['privacy.att_retention_days'], 'scope_type' => 'platform', 'scope_id' => null],
            new CallContext((string) Str::uuid7(), (string) Str::uuid7(),
                ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'settings.snapshot']));
    expect($probe->ok())->toBeTrue('Platform snapshot HTTP preflight: '.json_encode([
        'http_status' => $probe->httpStatus, 'error' => $probe->error?->value,
        'outcome' => $probe->outcome->value,
    ], JSON_THROW_ON_ERROR));
    expect(app(PolicySnapshot::class)->lastKnown('platform', null))->toBeNull();
    $settings = app(PolicySnapshotSettings::class);
    $tenant = app(TenantContext::class);
    $a = $tenant->runFor(TenantKey::platform(), fn () => $settings->resolve('privacy.att_retention_days'));
    $first = app(PolicySnapshot::class)->lastKnown('platform', null);
    expect(json_decode($first->keys, true, flags: JSON_THROW_ON_ERROR))->toBe(['privacy.att_retention_days']);
    $b = $tenant->runFor(TenantKey::platform(), fn () => $settings->resolve('privacy.att_retention_floor_days'));
    $row = app(PolicySnapshot::class)->lastKnown('platform', null);
    expect($a)->toBe($seed['snapshot']['values']['privacy.att_retention_days'])
        ->and($b)->toBe($seed['snapshot']['values']['privacy.att_retention_floor_days'])
        ->and(json_decode($row->keys, true, flags: JSON_THROW_ON_ERROR))->toBe(['privacy.att_retention_days', 'privacy.att_retention_floor_days'])
        ->and(json_decode($row->values, true, flags: JSON_THROW_ON_ERROR))->toEqual($seed['snapshot']['values']);
});

it('binds the carrier contract catalog for workspace and deployed image paths with the existing environment override', function (): void {
    $directory = storage_path('framework/testing/policy-snapshot-contracts-'.Str::uuid7());
    $workspace = $directory.'/workspace/apps/moderation';
    $image = $directory.'/image';
    $override = $directory.'/override';
    $previous = getenv('EDUFY_WIRE_CONTRACTS');
    $container = Container::getInstance();
    try {
        foreach ([$workspace, $image] as $base) {
            mkdir($base, 0700, true);
            file_put_contents($base.'/service.json', json_encode(['db' => ['schema' => 'moderation']], JSON_THROW_ON_ERROR));
        }
        // Only the directory topology is a fixture; actual HTTP coverage above uses the shipped contract schemas.
        foreach ([$directory.'/workspace/contracts', $image.'/contracts', $override] as $contracts) {
            mkdir($contracts.'/_shared', 0700, true);
        }
        $resolve = function (string $base): ContractCatalog {
            $isolated = new Application($base);
            $isolated->instance(ServiceIdentity::class, new ServiceIdentity('moderation'));
            (new OutboxServiceProvider($isolated))->register();
            $catalog = $isolated->make(ContractCatalog::class);
            expect($isolated->make(ContractCatalog::class))->toBe($catalog);

            return $catalog;
        };
        putenv('EDUFY_WIRE_CONTRACTS');
        expect($resolve($workspace)->contractsDir)->toBe($directory.'/workspace/contracts')
            ->and($resolve($image)->contractsDir)->toBe($image.'/contracts');
        putenv('EDUFY_WIRE_CONTRACTS='.$override);
        expect($resolve($workspace)->contractsDir)->toBe($override)
            ->and($resolve($image)->contractsDir)->toBe($override);
    } finally {
        Container::setInstance($container);
        putenv($previous === false ? 'EDUFY_WIRE_CONTRACTS' : 'EDUFY_WIRE_CONTRACTS='.$previous);
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('keeps snapshot event imports bound to the registering service when a component changes the catalog base path', function (): void {
    $base = $this->app->basePath();
    $directory = storage_path('framework/testing/policy-snapshot-catalog-'.Str::uuid7());
    mkdir($directory.'/bootstrap/catalog', 0700, true);
    foreach (['modules.json', 'data-ownership.json', 'capabilities.json'] as $file) {
        copy($base.'/bootstrap/catalog/'.$file, $directory.'/bootstrap/catalog/'.$file);
    }
    $registry = $this->app->make(EventRegistry::class);
    $this->app->forgetInstance(EventRegistry::class);
    (new OutboxServiceProvider($this->app))->register();
    try {
        $this->app->setBasePath($directory);
        expect(is_file($directory.'/service.json'))->toBeFalse()
            ->and($this->app->make(ServiceIdentity::class)->id)->toBe('moderation')
            ->and($this->app->make(EventRegistry::class)->definition(
                PolicySnapshotInvalidator::EVENT_NAME, PolicySnapshotInvalidator::EVENT_VERSION,
            )['subscribers'])->toBe(['moderation.policy_snapshot_invalidator']);
    } finally {
        $this->app->setBasePath($base);
        $this->app->instance(EventRegistry::class, $registry);
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('P1: a late older remember waits on a different runtime session and preserves the committed newer snapshot', function (): void {
    app(PolicySnapshot::class)->remember('platform', null, 5, ['concurrency.key' => 5], []);
    $directory = storage_path('framework/testing/policy-snapshot-'.Str::uuid7());
    mkdir($directory, 0700, true);
    $token = 'policy-snapshot-'.Str::random(12);
    $environment = ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
        'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME')];
    $script = dirname(__DIR__, 2).'/Fixtures/policy-snapshot-worker.php';
    $worker = fn (string $phase): Process => (new Process([PHP_BINARY, $script, json_encode([
        'directory' => $directory, 'phase' => $phase, 'name' => $token.'-'.$phase,
    ], JSON_THROW_ON_ERROR)], base_path(), $environment))->setTimeout(25);
    $new = $worker('new');
    $old = $worker('old');
    $await = function (callable $condition, Process $process): void {
        $deadline = microtime(true) + 12;
        while (! $condition()) {
            $process->checkTimeout();
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                throw new RuntimeException('Policy snapshot SQL barrier failed: '.$process->getOutput().$process->getErrorOutput());
            }
            usleep(10_000);
        }
    };
    try {
        $new->start();
        $await(fn (): bool => is_file($directory.'/locked'), $new);
        $old->start();
        $await(fn (): bool => DB::selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$token.'-old'])?->wait_event_type === 'Lock', $old);
        file_put_contents($directory.'/release', '1');
        expect($new->wait())->toBe(0)->and($old->wait())->toBe(0);
        $newResult = json_decode($new->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $oldResult = json_decode($old->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $row = app(PolicySnapshot::class)->lastKnown('platform', null);
        expect($newResult['login'])->toBe('moderation_runtime')->and($oldResult['login'])->toBe('moderation_runtime')
            ->and($newResult['backend_pid'])->not->toBe($oldResult['backend_pid'])
            ->and($oldResult['version'])->toBe(7)->and((int) $row->version)->toBe(7)
            ->and(json_decode($row->values, true, flags: JSON_THROW_ON_ERROR))->toBe(['concurrency.key' => 7]);
    } finally {
        file_put_contents($directory.'/release', '1');
        $new->stop(1);
        $old->stop(1);
        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});
