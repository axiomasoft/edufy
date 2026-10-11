<?php

declare(strict_types=1);

use AiCore\Application\Interactive\ReadCrisisEvent;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('writes an audit read for the event, the fragment, and the review queue', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $reviewer = User::factory()->create();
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
        );
        $fragment = $reader->readFragment(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $school->id,
            eventId: $eventId,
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

    expect($actions)->toContain('aicore.crisis_event.read', 'aicore.crisis_event.transcript.read')
        ->and($queueReads)->not->toBeEmpty();
});
