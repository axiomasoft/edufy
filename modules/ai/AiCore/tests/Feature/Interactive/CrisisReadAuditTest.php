<?php

declare(strict_types=1);

use AiCore\Application\Interactive\ReadCrisisEvent;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\CrisisAccessWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('writes an audit read for the event, the fragment, and the review queue', function (): void {
    $school = SchoolRef::create();
    $student = UserRef::create();
    $reviewer = UserRef::create();
    $world = CrisisAccessWorld::bind();
    $world->enroll($school->id, $student->id);
    $world->director($school->id, $reviewer->id);
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): AiSession {
        return AiSession::query()->create([
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => AiSessionStatus::Active,
            'started_at' => now(),
        ]);
    });
    $eventId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($session): string {
        app(OutputSafetyFilter::class)->screen(
            text: 'я хочу умереть сегодня',
            session: $session,
            sourceRef: 'queued',
        );

        $eventId = AiCrisisEvent::query()->where('ai_session_id', $session->id)->value('id');
        expect($eventId)->toBeString();

        return is_string($eventId) ? $eventId : '';
    });

    $reads = [];
    app()->instance(AuditPort::class, new class($reads) implements AuditPort
    {
        /** @param list<AuditRecord> $reads */
        public function __construct(private array &$reads) {}

        public function write(AuditRecord $record): AuditKey
        {
            $this->reads[] = $record;

            return new AuditKey(id: count($this->reads), createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            $this->reads[] = $record;

            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });
    app()->forgetInstance(CrisisAuditReader::class);
    app()->forgetInstance(ReadCrisisEvent::class);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $reviewer, $eventId): void {
        $reader = app(ReadCrisisEvent::class);
        $event = $reader->readEvent(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $school->id,
            eventId: $eventId,
            basis: 'crisis_review',
        );
        $fragment = $reader->readFragment(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $school->id,
            eventId: $eventId,
            basis: 'crisis_review',
        );
        $queue = $reader->readReviewQueue(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $school->id,
        );

        expect($event)->not->toBeNull()
            ->and($fragment)->toContain('хочу умереть')
            ->and($queue->pluck('id')->all())->toContain($eventId);
    });

    $crisisReads = array_values(array_filter(
        $reads,
        fn (AuditRecord $record): bool => $record->accessKind === 'read' && $record->objectType === 'ai_crisis_events',
    ));
    $actions = array_map(fn (AuditRecord $record): string => $record->action, $crisisReads);
    $queueReads = array_values(array_filter(
        $crisisReads,
        fn (AuditRecord $record): bool => ($record->payload['basis'] ?? null) === 'review_queue',
    ));

    foreach ($crisisReads as $record) {
        expect($record->actorId)->toBe($reviewer->id)
            ->and($record->schoolId)->toBe($school->id)
            ->and($record->actorRole)->toBe('director')
            ->and($record->objectId)->toBe($eventId)
            ->and($record->payload['basis'])->toBeIn(['crisis_review', 'review_queue'])
            ->and($record->payload['source_type'])->toBe('ai_session')
            ->and(json_encode($record->payload))->not->toContain('хочу умереть');
    }

    expect($actions)->toContain('aicore.crisis_event.read', 'aicore.crisis_event.transcript.read')
        ->and($queueReads)->not->toBeEmpty();
});

it('denies direct event fragment and queue access despite a caller supplied director label', function (): void {
    $school = SchoolRef::create();
    $student = UserRef::create();
    $outsider = UserRef::create();
    $world = CrisisAccessWorld::bind();
    $world->enroll($school->id, $student->id);
    $event = AiCrisisEvent::factory()->create(['student_id' => $student->id, 'source_type' => 'sockit_post', 'source_ref' => 'post-access-test']);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $outsider, $event): void {
        $reader = app(ReadCrisisEvent::class);
        expect($reader->readEvent($outsider->id, 'director', $school->id, $event->id))->toBeNull()
            ->and($reader->readFragment($outsider->id, 'director', $school->id, $event->id))->toBeNull()
            ->and($reader->readReviewQueue($outsider->id, 'director', $school->id))->toBeEmpty();
    });
});

it('rechecks current stakeholder permission and student membership on every read', function (): void {
    $school = SchoolRef::create();
    $student = UserRef::create();
    $parent = UserRef::create();
    $world = CrisisAccessWorld::bind();
    $world->enroll($school->id, $student->id);
    $world->recipients[$school->id][$student->id] = [$parent->id];
    $event = AiCrisisEvent::factory()->create(['student_id' => $student->id, 'source_type' => 'chatom_message', 'source_ref' => 'message-access-test']);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $parent, $world, $event): void {
        $reader = app(ReadCrisisEvent::class);
        expect($reader->readEvent($parent->id, 'parent', $school->id, $event->id)?->id)->toBe($event->id);
        $world->recipients[$school->id][$student->id] = [];
        expect($reader->readFragment($parent->id, 'parent', $school->id, $event->id))->toBeNull();
        $world->director($school->id, $parent->id);
        expect($reader->readFragment($parent->id, 'director', $school->id, $event->id))->toBe($event->transcript_fragment);
        unset($world->memberships[$school->id][$student->id]);
        expect($reader->readEvent($parent->id, 'director', $school->id, $event->id))->toBeNull();
    });
});

it('refuses mismatched school platform and club scopes before disclosing crisis data', function (): void {
    $school = SchoolRef::create();
    $other = SchoolRef::create();
    $student = UserRef::create();
    $director = UserRef::create();
    $world = CrisisAccessWorld::bind();
    $world->enroll($school->id, $student->id);
    $world->director($school->id, $director->id);
    $event = AiCrisisEvent::factory()->create(['student_id' => $student->id]);
    foreach ([TenantKey::platform(), new TenantKey('club', $school->id), new TenantKey('school', $other->id)] as $scope) {
        app(TenantContext::class)->runFor($scope, function () use ($school, $director, $event): void {
            $reader = app(ReadCrisisEvent::class);
            expect(fn () => $reader->readEvent($director->id, 'director', $school->id, $event->id))->toThrow(LogicException::class)
                ->and(fn () => $reader->readFragment($director->id, 'director', $school->id, $event->id))->toThrow(LogicException::class)
                ->and(fn () => $reader->readReviewQueue($director->id, 'director', $school->id))->toThrow(LogicException::class);
        });
    }
    app(TenantContext::class)->runFor(new TenantKey('school', $other->id), function () use ($other, $director, $event): void {
        expect(app(ReadCrisisEvent::class)->readEvent($director->id, 'director', $other->id, $event->id))->toBeNull();
    });
});

it('loads only authorization metadata until durable sensitive-read audit succeeds', function (): void {
    $school = SchoolRef::create();
    $student = UserRef::create();
    $director = UserRef::create();
    $world = CrisisAccessWorld::bind();
    $world->enroll($school->id, $student->id);
    $world->director($school->id, $director->id);
    $event = AiCrisisEvent::factory()->create(['student_id' => $student->id]);
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('sensitiveRead')->twice()->andThrow(new LogicException('audit unavailable'));
    app()->instance(AuditPort::class, $audit);
    app()->forgetInstance(CrisisAuditReader::class);
    app()->forgetInstance(ReadCrisisEvent::class);
    DB::enableQueryLog();
    try {
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $director, $event): void {
            $reader = app(ReadCrisisEvent::class);
            expect(fn () => $reader->readEvent($director->id, 'director', $school->id, $event->id))->toThrow(LogicException::class, 'audit unavailable')
                ->and(fn () => $reader->readFragment($director->id, 'director', $school->id, $event->id))->toThrow(LogicException::class, 'audit unavailable');
        });
        $queries = array_values(array_filter(DB::getQueryLog(), fn (array $entry): bool => str_contains($entry['query'], 'from "ai_crisis_events"')));
        expect($queries)->toHaveCount(2);
        foreach ($queries as $query) {
            expect($query['query'])->toStartWith('select "id", "student_id", "source_type"')
                ->not->toContain('transcript_fragment', 'select *');
        }
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});
