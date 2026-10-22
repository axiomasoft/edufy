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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Crisis\DeliverCrisisInbox;
use Notifications\Application\Crisis\RecordCrisisInbox;
use Notifications\Application\Ports\School\CrisisStakeholderReader;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use Notifications\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once dirname(__DIR__, 5).'/tools/testing/TransportPublicationFixture.php';

const CRISIS_INBOX_PARENTS = ['01920000-0000-7000-8000-0000000000b1', '01920000-0000-7000-8000-0000000000b2'];

beforeEach(function (): void {
    DB::table('ntf_categories')->insert([
        'id' => (string) Str::uuid7(), 'key' => 'crisis', 'owner_module' => 'aicore', 'is_crisis_floor' => true,
        'default_enabled' => true, 'allowed_channels' => json_encode(['inapp', 'push', 'email', 'sms']),
        'description' => 'Mandatory crisis floor', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('aicore');
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/native-crisis-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('NOTIFICATIONS_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('NOTIFICATIONS_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    $this->schoolDouble = (new DoubleServer($catalog->contractsDir, 'school', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/nativeCrisis-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $schoolEndpoint = $this->schoolDouble->endpoint();
    putenv('NOTIFICATIONS_SCHOOL_URL='.$schoolEndpoint->baseUrl);
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL='.substr($schoolEndpoint->authorization(), 7));
    $this->school = (string) Str::uuid7();
    $this->student = (string) Str::uuid7();
    $this->crisis = (string) Str::uuid7();
    nativeCrisisPlan($this->double, $this->schoolDouble);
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

function nativeCrisisPlan(DoubleServer $double, DoubleServer $schoolDouble, array $parents = CRISIS_INBOX_PARENTS, string $scenario = 'success', string $contacts = 'active'): void
{
    $rows = [];
    $refusals = [];
    foreach ($parents as $index => $parent) {
        if ($contacts === 'revoked' && $index === 1) {
            $refusals[] = ['account_id' => $parent, 'disposition' => 'revoked'];

            continue;
        }
        $rows[] = ['account_id' => $parent, 'canonical_account_id' => $contacts === 'merged' && $index === 1 ? $parents[0] : $parent,
            'channel' => 'in_app', 'disposition' => $contacts === 'merged' && $index === 1 ? 'merged' : 'active', 'revision' => 1];
    }
    $schoolDouble->plan([
        'school.audience.resolve' => ['scenario' => $scenario, 'data' => ['result' => ['actor_ids' => $parents, 'complete' => true]]],
    ]);
    $double->plan([
        'identity.contacts.resolve' => ['scenario' => 'success', 'data' => ['result' => ['contacts' => $rows, 'refusals' => $refusals]]],
    ]);
}

function nativeCrisisEvent(?string $school = null, ?array $payload = null): EventEnvelopeData
{
    return new EventEnvelopeData((string) Str::uuid7(), 'aicore.crisis.detected', 1, new DateTimeImmutable,
        $school ?? test()->school, ['type' => 'user', 'id' => (string) Str::uuid7()],
        $payload ?? ['student_id' => test()->student, 'crisis_event_id' => test()->crisis]);
}

function nativeCrisisReceive(?EventEnvelopeData $event = null, int $expected = 1): EventEnvelopeData
{
    $event ??= nativeCrisisEvent();
    TransportPublicationFixture::publish(event: $event, producer: 'aicore', consumer: RecordCrisisInbox::CONSUMER);
    expect(app(Relay::class)->consumeLocal(RecordCrisisInbox::CONSUMER, limit: 1))->toBe($expected);

    return $event;
}

function nativeCrisisRows(): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), fn () => Notification::query()->orderBy('notifiable_id')->get()->all());
}

function nativeCrisisReceipts(): array
{
    return DB::table('carrier_outbox')->where('name', 'notifications.crisis.inbox_delivered')->get()->all();
}

it('defers owner reads then atomically commits all current parent inboxes and one scoped receipt', function (): void {
    $noRead = Mockery::mock(CrisisStakeholderReader::class);
    $noRead->shouldNotReceive('recipientUserIds');
    app()->instance(CrisisStakeholderReader::class, $noRead);
    $event = nativeCrisisReceive();
    expect(DB::table('carrier_intents')->sole()->state)->toBe('pending')
        ->and(OwnerRuntimeFixture::deliveries($event->eventId)[0]->disposition)->toBe('deferred')
        ->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
    app()->forgetInstance(CrisisStakeholderReader::class);
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(HttpCrisisStakeholderReader::class);
    $otherSchool = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool), function () use ($otherSchool): void {
        expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])
            ->and(app(TenantContext::class)->key()->id)->toBe($otherSchool);
    });
    $rows = nativeCrisisRows();
    expect(array_map(fn (Notification $row): string => $row->notifiable_id, $rows))->toBe(CRISIS_INBOX_PARENTS)
        ->and($rows[0]->school_id)->toBe($this->school)->and($rows[0]->data)->toEqual([
            'event_id' => $event->eventId, 'event_name' => 'aicore.crisis.detected',
            'crisis_event_id' => $this->crisis, 'student_id' => $this->student,
        ]);
    $receipts = nativeCrisisReceipts();
    expect($receipts)->toHaveCount(1)->and($receipts[0]->origin_scope_type)->toBe('school')->and($receipts[0]->origin_scope_id)->toBe($this->school);
    $payload = json_decode($receipts[0]->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($payload['source_event_id'])->toBe($event->eventId)->and($payload['crisis_event_id'])->toBe($this->crisis)
        ->and($payload['student_id'])->toBe($this->student)->and($payload['parent_recipient_ids'])->toBe(CRISIS_INBOX_PARENTS)
        ->and($payload['channel'])->toBe('inapp')->and($payload)->not->toHaveKey('transcript_fragment');
    nativeCrisisReceive($event, expected: 0);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 0])
        ->and(nativeCrisisRows())->toHaveCount(2)->and(nativeCrisisReceipts())->toHaveCount(1);
});

it('persists mandatory native inboxes despite disabled optional channels and daily digest', function (): void {
    foreach (CRISIS_INBOX_PARENTS as $parent) {
        foreach ([NotificationChannel::Push, NotificationChannel::Email, NotificationChannel::Sms] as $channel) {
            NotificationPreference::query()->create(['user_id' => $parent, 'category' => NotificationCategory::Crisis, 'channel' => $channel, 'is_enabled' => false]);
        }
        DB::table('carrier_policy_override')->insert(['scope_type' => 'user', 'scope_id' => $parent,
            'setting_key' => 'ntf.digest_mode', 'value' => json_encode('daily_digest'), 'updated_at' => now()]);
    }
    nativeCrisisReceive();
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0]);
    foreach (nativeCrisisRows() as $row) {
        expect($row->delivered_in_digest)->toBeFalse()->and($row->read_at)->toBeNull();
    }
    expect(app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => NotificationDeliveryIntent::query()->count()))->toBe(0)
        ->and(nativeCrisisReceipts())->toHaveCount(1);
});

it('retains missing parent proof or owner outage and resolves current parents again on recovery', function (string $scenario): void {
    nativeCrisisReceive();
    nativeCrisisPlan($this->double, $this->schoolDouble, parents: [], scenario: $scenario);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])
        ->and(DB::table('carrier_intents')->sole()->state)->toBe('uncertain')
        ->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
    nativeCrisisPlan($this->double, $this->schoolDouble, parents: [CRISIS_INBOX_PARENTS[1]]);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(array_map(fn (Notification $row): string => $row->notifiable_id, nativeCrisisRows()))->toBe([CRISIS_INBOX_PARENTS[1]]);
})->with(['success', 'unavailable']);

it('requires a current native inbox for every mandatory parent without partial effects or alias guessing', function (string $contacts): void {
    nativeCrisisReceive();
    nativeCrisisPlan($this->double, $this->schoolDouble, contacts: $contacts);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])
        ->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
    nativeCrisisPlan($this->double, $this->schoolDouble);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(nativeCrisisRows())->toHaveCount(2)->and(nativeCrisisReceipts())->toHaveCount(1);
})->with(['revoked', 'merged']);

it('rolls back native inboxes receipt and confirmation together and recovers without a duplicate', function (): void {
    nativeCrisisReceive();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $fired = false;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$fired): void {
        if (! $fired && str_contains($query->sql, 'insert into "carrier_outbox"') && in_array('notifications.crisis.inbox_delivered', $query->bindings, true)) {
            $fired = true;
            throw new RuntimeException('injected inbox receipt rollback');
        }
    });
    try {
        expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1]);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($fired)->toBeTrue()->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(nativeCrisisRows())->toHaveCount(2)->and(nativeCrisisReceipts())->toHaveCount(1);
});

it('retains a confirmed commit after a lost acknowledgment and never repeats its inbox effect', function (): void {
    nativeCrisisReceive();
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $fired = false;
    $connection->getEventDispatcher()->listen(TransactionCommitted::class, function () use (&$fired): void {
        if (! $fired) {
            $fired = true;
            throw new RuntimeException('injected lost inbox commit acknowledgment');
        }
    });
    try {
        expect(app(DeliverCrisisInbox::class)->execute()['unresolved'])->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    expect($fired)->toBeTrue()->and(DB::table('carrier_intents')->sole()->state)->toBe('confirmed')
        ->and(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 0])
        ->and(nativeCrisisRows())->toHaveCount(2)->and(nativeCrisisReceipts())->toHaveCount(1);
});

it('rejects platform scope and recipient injection before an inbox intent or ACK', function (string $invalid): void {
    $event = nativeCrisisEvent();
    $bad = new EventEnvelopeData($event->eventId, $event->name, 1, $event->occurredAt,
        $invalid === 'platform' ? null : $event->schoolId, $event->actor,
        $invalid === 'recipients' ? $event->payload + ['recipient_ids' => CRISIS_INBOX_PARENTS] : $event->payload);
    nativeCrisisReceive($bad);
    expect(DB::table('carrier_intents')->count())->toBe(0)->and(DB::table('carrier_inbox')->where('event_id', $event->eventId)->count())->toBe(0)
        ->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([])
        ->and(OwnerRuntimeFixture::deliveries($event->eventId)[0]->state)->toBe('pending');
})->with(['platform', 'recipients']);

it('refuses owner reads inside an open SQL transaction and preserves the deferred intent', function (): void {
    nativeCrisisReceive();
    DB::transaction(fn () => expect(fn () => app(DeliverCrisisInbox::class)->execute())->toThrow(LogicException::class, 'outside SQL locks'));
    expect(DB::table('carrier_intents')->sole()->state)->toBe('pending')->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
});

it('keeps an unconfigured School reader unavailable without a fake parent or receipt', function (): void {
    nativeCrisisReceive();
    putenv('NOTIFICATIONS_SCHOOL_URL');
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL');
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(SchoolCrisisStakeholderReader::class)
        ->and(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])
        ->and(nativeCrisisRows())->toBe([])->and(nativeCrisisReceipts())->toBe([]);
});
