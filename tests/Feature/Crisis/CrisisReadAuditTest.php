<?php

declare(strict_types=1);

use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Contracts\CrisisReportData;
use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use AiCore\Policies\CrisisEventPolicy;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    crisisP10Seed();
});

it('writes read audit events with actor and basis without leaking transcript text', function (): void {
    $fixture = crisisP10Fixture();
    $reads = [];
    app()->instance(AuditPort::class, new class($reads) implements AuditPort
    {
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

    $eventId = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(ReportCrisisEvent::class)->execute(data: new CrisisReportData(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        triggerSource: 'prescreen_fork',
        category: 'self_harm',
        actionTaken: 'notify_staff',
        transcriptFragment: 'секретный фрагмент переписки',
        sourceType: CrisisSourceType::ChatomMessage->value,
        sourceRef: 'msg-ref-audit',
    )));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $eventId, &$reads): void {
        $reader = app(CrisisAuditReader::class);
        $event = $reader->readEvent(
            actorId: $fixture['director']->id,
            actorRole: 'director',
            schoolId: $fixture['school']->id,
            eventId: $eventId,
            basis: 'crisis_review',
            sourceType: CrisisSourceType::ChatomMessage->value,
            read: fn () => $reader->find(eventId: $eventId),
        );
        $fragment = $reader->readFragment(
            actorId: $fixture['director']->id,
            actorRole: 'director',
            schoolId: $fixture['school']->id,
            eventId: $eventId,
            basis: 'crisis_review',
            sourceType: CrisisSourceType::ChatomMessage->value,
            read: fn () => $event?->transcript_fragment,
        );

        expect($fragment)->toBeString()
            ->and($reads)->toHaveCount(2);

        foreach ($reads as $record) {
            expect($record->payload)->not->toHaveKey('transcript_fragment')
                ->and(json_encode($record->payload))->not->toContain('секретный фрагмент');
            if (($record->payload['basis'] ?? null) !== null) {
                expect($record->payload['basis'])->toBe('crisis_review');
            }
        }
    });
});

it('denies crisis access to unrelated school staff without basis roles', function (): void {
    $fixture = crisisP10Fixture();
    $outsider = User::factory()->create();
    $event = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): AiCrisisEvent => AiCrisisEvent::factory()->create([
        'student_id' => $fixture['student']->id,
        'source_type' => CrisisSourceType::SockitPost->value,
        'source_ref' => 'post-1',
    ]));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($outsider, $event): void {
        expect(app(CrisisEventPolicy::class)->view(actorId: $outsider->id, event: $event))->toBeFalse();
    });
});
