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
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Crisis\DeliverCrisisInbox;
use Notifications\Application\Crisis\RecordCrisisInbox;
use Notifications\Application\Ports\School\CrisisStakeholderReader;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;

/*
 * P5.5 crisis contour, Notifications side: current School proof is mandatory for the parent inbox. An unavailable or
 * unconfigured School keeps the intent uncertain with no fake parent and no receipt (crisis-delivery-predicates.md);
 * the crisis content never reaches a log record, an exception text or a stored inbox row.
 */
uses(ServiceTestCase::class, CommittedDatabase::class);

require_once dirname(__DIR__, 6).'/tools/testing/TransportPublicationFixture.php';

const CRISIS_CONTOUR_PARENTS = ['01920000-0000-7000-8000-0000000000e1', '01920000-0000-7000-8000-0000000000e2'];
const CRISIS_CONTOUR_FRAGMENT = 'CRISIS-FRAGMENT-5c1d private excerpt';

beforeEach(function (): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('aicore');
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/crisis-contour-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('NOTIFICATIONS_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('NOTIFICATIONS_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    $this->schoolDouble = (new DoubleServer($catalog->contractsDir, 'school', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/crisisContour-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $schoolEndpoint = $this->schoolDouble->endpoint();
    putenv('NOTIFICATIONS_SCHOOL_URL='.$schoolEndpoint->baseUrl);
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL='.substr($schoolEndpoint->authorization(), 7));
    $this->school = (string) Str::uuid7();
    $this->student = (string) Str::uuid7();
    $this->crisis = (string) Str::uuid7();
    $this->logs = new TestHandler;
    Log::swap(new Logger(new MonologLogger('testing', [$this->logs]), app('events')));
    crisisContourPlan($this->double, $this->schoolDouble);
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

function crisisContourPlan(DoubleServer $double, DoubleServer $schoolDouble, string $scenario = 'success'): void
{
    $rows = array_map(fn (string $id): array => ['account_id' => $id, 'canonical_account_id' => $id, 'channel' => 'in_app',
        'disposition' => 'active', 'revision' => 1], CRISIS_CONTOUR_PARENTS);
    $schoolDouble->plan([
        'school.audience.resolve' => ['scenario' => $scenario, 'data' => ['result' => ['actor_ids' => CRISIS_CONTOUR_PARENTS, 'complete' => true]]],
    ]);
    $double->plan([
        'identity.contacts.resolve' => ['scenario' => 'success', 'data' => ['result' => ['contacts' => $rows, 'refusals' => []]]],
    ]);
}

function crisisContourReceive(array $payload = [], int $expected = 1): EventEnvelopeData
{
    $event = new EventEnvelopeData((string) Str::uuid7(), 'aicore.crisis.detected', 1, new DateTimeImmutable, test()->school,
        ['type' => 'user', 'id' => (string) Str::uuid7()], $payload + ['student_id' => test()->student, 'crisis_event_id' => test()->crisis]);
    TransportPublicationFixture::publish(event: $event, producer: 'aicore', consumer: RecordCrisisInbox::CONSUMER);
    expect(app(Relay::class)->consumeLocal(RecordCrisisInbox::CONSUMER, limit: 1))->toBe($expected);

    return $event;
}

function crisisContourRows(): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), fn () => Notification::query()->get()->all());
}

function crisisContourReceipts(): int
{
    return DB::table('carrier_outbox')->where('name', 'notifications.crisis.inbox_delivered')->count();
}

function crisisContourLogs(): string
{
    return json_encode(array_map(fn (LogRecord $record): array => [$record->message, $record->context], test()->logs->getRecords()), JSON_THROW_ON_ERROR);
}

it('keeps the intent uncertain with no fake parent or receipt while School is unavailable then delivers on recovery', function (): void {
    crisisContourReceive();
    crisisContourPlan($this->double, $this->schoolDouble, scenario: 'unavailable');

    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])
        ->and(DB::table('carrier_intents')->sole()->state)->toBe('uncertain')
        ->and(crisisContourRows())->toBe([])->and(crisisContourReceipts())->toBe(0);

    crisisContourPlan($this->double, $this->schoolDouble);
    expect(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(crisisContourRows())->toHaveCount(2)->and(crisisContourReceipts())->toBe(1);
});

it('keeps an unconfigured School closed and logs only the failure class', function (): void {
    $event = crisisContourReceive();
    putenv('NOTIFICATIONS_SCHOOL_URL');
    putenv('NOTIFICATIONS_SCHOOL_CREDENTIAL');

    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(SchoolCrisisStakeholderReader::class)
        ->and(app(DeliverCrisisInbox::class)->execute())->toBe(['delivered' => 0, 'unresolved' => 1])
        ->and(crisisContourRows())->toBe([])->and(crisisContourReceipts())->toBe(0);
    $warning = array_values(array_filter($this->logs->getRecords(), fn (LogRecord $record): bool => $record->message === 'notifications.crisis.inbox_unresolved'));
    expect($warning)->toHaveCount(1)
        ->and(array_keys($warning[0]->context))->toBe(['event_id', 'exception'])
        ->and($warning[0]->context['event_id'])->toBe($event->eventId)
        ->and(crisisContourLogs())->not->toContain('CRISIS-FRAGMENT');
});

it('refuses a crisis signal that carries content before any intent and keeps the content out of text, logs and rows', function (): void {
    $caught = null;
    try {
        app(RecordCrisisInbox::class)->intent(new EventEnvelopeData((string) Str::uuid7(), 'aicore.crisis.detected', 1, new DateTimeImmutable,
            $this->school, ['type' => 'user', 'id' => (string) Str::uuid7()],
            ['student_id' => $this->student, 'crisis_event_id' => $this->crisis, 'transcript_fragment' => CRISIS_CONTOUR_FRAGMENT]));
    } catch (Throwable $error) {
        $caught = $error;
    }
    // The intent guard needs the school tenant; outside it the refusal is still a text-only LogicException.
    expect($caught)->toBeInstanceOf(Throwable::class)
        ->and($caught->getMessage())->not->toContain('CRISIS-FRAGMENT')->and($caught->getTraceAsString())->not->toContain('CRISIS-FRAGMENT');

    $event = crisisContourReceive(['transcript_fragment' => CRISIS_CONTOUR_FRAGMENT]);
    $rejected = json_encode([DB::table('carrier_intents')->get()->all(), DB::table('carrier_inbox')->get()->all(),
        DB::table('carrier_outbox')->get()->all(), OwnerRuntimeFixture::deliveries($event->eventId), crisisContourRows()], JSON_THROW_ON_ERROR);
    expect(DB::table('carrier_intents')->count())->toBe(0)->and(crisisContourRows())->toBe([])->and(crisisContourReceipts())->toBe(0)
        ->and($rejected)->not->toContain('CRISIS-FRAGMENT')->and(crisisContourLogs())->not->toContain('CRISIS-FRAGMENT');
});

it('detects content in the log so the clean runs above are a real proof', function (): void {
    Log::warning('canary', ['message' => CRISIS_CONTOUR_FRAGMENT]);

    expect(crisisContourLogs())->toContain('CRISIS-FRAGMENT');
});
