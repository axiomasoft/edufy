<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\TransportPublicationFixture;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Crisis\DeliverManualCrisisInbox;
use Notifications\Application\Crisis\RecordManualCrisisInbox;
use Notifications\Application\Ports\School\ManualCrisisStaffAudience;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationPreference;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once dirname(__DIR__, 5).'/tools/testing/TransportPublicationFixture.php';

const MANUAL_CRISIS_STAFF = ['01920000-0000-7000-8000-0000000000d1', '01920000-0000-7000-8000-0000000000d2'];

beforeEach(function (): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('moderation');
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/manual-crisis-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('NOTIFICATIONS_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('NOTIFICATIONS_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    $this->schoolDouble = (new DoubleServer($catalog->contractsDir, 'school', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/manualCrisis-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $schoolEndpoint = $this->schoolDouble->endpoint();
    putenv('NOTIFICATIONS_SCHOOL_URL='.$schoolEndpoint->baseUrl);
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL='.substr($schoolEndpoint->authorization(), 7));
    $this->school = (string) Str::uuid7();
    $this->report = (string) Str::uuid7();
    manualCrisisPlan($this->double, $this->schoolDouble);
});

afterEach(function (): void {
    $this->double->stop();
    $this->schoolDouble->stop();
    putenv('NOTIFICATIONS_IDENTITY_URL');
    putenv('NOTIFICATIONS_IDENTITY_CREDENTIAL');
    putenv('NOTIFICATIONS_SCHOOL_URL');
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL');
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function manualCrisisPlan(DoubleServer $double, DoubleServer $schoolDouble, string $scenario = 'success', bool $revoked = false, array $staff = MANUAL_CRISIS_STAFF): void
{
    $rows = [];
    $refusals = [];
    foreach ($staff as $i => $id) {
        if ($revoked && $i === 1) {
            $refusals[] = ['account_id' => $id, 'disposition' => 'revoked'];
        } else {
            $rows[] = ['account_id' => $id, 'canonical_account_id' => $id, 'channel' => 'in_app', 'disposition' => 'active', 'revision' => 1];
        }
    }
    $schoolDouble->plan([
        'school.audience.resolve' => ['scenario' => $scenario, 'data' => ['result' => ['actor_ids' => $staff, 'complete' => true]]],
    ]);
    $double->plan([
        'identity.contacts.resolve' => ['scenario' => 'success', 'data' => ['result' => ['contacts' => $rows, 'refusals' => $refusals]]],
    ]);
}

function manualCrisisEvent(): EventEnvelopeData
{
    return new EventEnvelopeData((string) Str::uuid7(), RecordManualCrisisInbox::EVENT, 1, new DateTimeImmutable,
        test()->school, ['type' => 'system', 'id' => null], ['report_id' => test()->report, 'trigger_source' => 'manual_report_danger']);
}

function manualCrisisReceive(?EventEnvelopeData $event = null, int $expected = 1): EventEnvelopeData
{
    $event ??= manualCrisisEvent();
    TransportPublicationFixture::publish($event, 'moderation', RecordManualCrisisInbox::CONSUMER);
    expect(app(Relay::class)->consumeLocal(RecordManualCrisisInbox::CONSUMER, limit: 1))->toBe($expected);

    return $event;
}

function manualCrisisRows(): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school),
        fn () => Notification::query()->where('notifications.school_id', test()->school)->orderBy('notifiable_id')->get()->all());
}

it('records only local declaration and intent under the delivery fence then commits every current staff inbox', function (): void {
    $noRead = Mockery::mock(ManualCrisisStaffAudience::class);
    $noRead->shouldNotReceive('currentAdminIds');
    app()->instance(ManualCrisisStaffAudience::class, $noRead);
    $event = manualCrisisReceive();
    expect(manualCrisisRows())->toBe([])->and(DB::table('carrier_intents')->sole()->state)->toBe('pending');
    $category = NotificationCategoryRecord::query()->where('key', RecordManualCrisisInbox::CATEGORY)->sole();
    expect($category->owner_module)->toBe('moderation')->and($category->is_crisis_floor)->toBeTrue();
    app()->forgetInstance(ManualCrisisStaffAudience::class);
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0]);
    $rows = manualCrisisRows();
    expect(array_map(fn (Notification $row): string => $row->notifiable_id, $rows))->toBe(MANUAL_CRISIS_STAFF)
        ->and($rows[0]->data)->toEqual(['event_id' => $event->eventId, 'event_name' => RecordManualCrisisInbox::EVENT, 'report_id' => $this->report])
        ->and(DB::table('carrier_outbox')->where('name', 'notifications.crisis.inbox_delivered')->count())->toBe(0);
    manualCrisisReceive($event, 0);
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 0])->and(manualCrisisRows())->toHaveCount(2);
});

it('retains uncertainty without partial delivery on audience outage, missing staff and revoked contacts', function (): void {
    manualCrisisReceive();
    manualCrisisPlan($this->double, $this->schoolDouble, scenario: 'unavailable');
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])->and(manualCrisisRows())->toBe([]);
    manualCrisisPlan($this->double, $this->schoolDouble, staff: []);
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])->and(manualCrisisRows())->toBe([]);
    manualCrisisPlan($this->double, $this->schoolDouble, revoked: true);
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])->and(manualCrisisRows())->toBe([]);
    manualCrisisPlan($this->double, $this->schoolDouble);
    expect(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])->and(manualCrisisRows())->toHaveCount(2);
});

it('deduplicates the logical report even if two authenticated events carry it', function (): void {
    manualCrisisReceive();
    manualCrisisReceive();
    app(DeliverManualCrisisInbox::class)->execute();
    expect(manualCrisisRows())->toHaveCount(2)
        ->and(DB::table('carrier_intents')->where('kind', RecordManualCrisisInbox::KIND)->where('state', 'confirmed')->count())->toBe(2);
});

it('preserves the mandatory floor despite opt out and a lost commit acknowledgement', function (): void {
    manualCrisisReceive();
    foreach (MANUAL_CRISIS_STAFF as $id) {
        NotificationPreference::query()->create(['user_id' => $id, 'category' => new CategoryKey(RecordManualCrisisInbox::CATEGORY),
            'channel' => NotificationChannel::Email, 'is_enabled' => false]);
    }
    expect(fn () => DB::transaction(fn () => NotificationPreference::query()->create([
        'user_id' => MANUAL_CRISIS_STAFF[0], 'category' => new CategoryKey(RecordManualCrisisInbox::CATEGORY),
        'channel' => NotificationChannel::InApp, 'is_enabled' => false,
    ])))->toThrow(QueryException::class, 'Mandatory category in-app preference cannot be disabled');
    $lost = false;
    app('events')->listen(TransactionCommitted::class, function () use (&$lost): void {
        if (! $lost && DB::table('carrier_intents')->where('kind', RecordManualCrisisInbox::KIND)->where('state', 'confirmed')->exists()) {
            $lost = true;
            throw new RuntimeException('Simulated lost acknowledgement after commit.');
        }
    });
    app(DeliverManualCrisisInbox::class)->execute();
    expect($lost)->toBeTrue()->and(manualCrisisRows())->toHaveCount(2)
        ->and(DB::table('carrier_intents')->sole()->state)->toBe('confirmed')
        ->and(app(DeliverManualCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 0]);
});

it('refuses caller transactions before any audience read', function (): void {
    $staff = Mockery::mock(ManualCrisisStaffAudience::class);
    $staff->shouldNotReceive('currentAdminIds');
    app()->instance(ManualCrisisStaffAudience::class, $staff);
    DB::transaction(function (): void {
        expect(fn () => app(DeliverManualCrisisInbox::class)->execute())->toThrow(LogicException::class);
    });
});
