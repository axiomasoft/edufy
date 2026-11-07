<?php

declare(strict_types=1);

use AiCore\Application\Observations\LearningObservationLifecycle;
use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable observation lifecycle adapters by default in AiCoreServiceProvider', function (): void {
    expect(fn () => app(LearningObservationLifecycle::class)->submitCandidate([
        'actor_id' => 'u1',
        'student_id' => 'u1',
        'session_id' => 's1',
        'context_kind' => 'school',
        'school_id' => 'sch-1',
        'source_kind' => 'message',
        'source_id' => 'm1',
        'claim_text' => 'Освоил тему',
    ]))->toThrow(CapabilityUnavailable::class);
});

it('executes full observation lifecycle (submit -> accept -> source correction r1->r2 -> viewer delete vs global delete vs legal hold) on PG16 idt_knowledge_map', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(ObservationDecisionAuthorityPort::class, $witness);
    app()->instance(ObservationSourceCustodyPort::class, $witness);

    $lifecycle = app(LearningObservationLifecycle::class);
    $studentId = (string) Str::uuid7();
    $schoolA = (string) Str::uuid7();
    $schoolB = (string) Str::uuid7();
    $disciplineId = (string) Str::uuid7();
    $sessionId = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolA), function () use ($lifecycle, $witness, $studentId, $schoolA, $schoolB, $disciplineId, $sessionId): void {
        $witness->sources['message:msg-frac-1'] = [
            'status' => 'available',
            'source_id' => 'msg-frac-1',
            'source_kind' => 'message',
            'source_content_revision' => 'rev-1',
            'observed_at' => '2026-10-15T10:00:00.000000Z',
            'superseded_by_revision' => null,
        ];

        $candidate = $lifecycle->submitCandidate([
            'actor_id' => $studentId,
            'student_id' => $studentId,
            'session_id' => $sessionId,
            'context_kind' => 'school',
            'school_id' => $schoolA,
            'discipline_id' => $disciplineId,
            'topic' => 'fractions',
            'source_kind' => 'message',
            'source_id' => 'msg-frac-1',
            'claim_text' => 'Верно привёл дроби к общему знаменателю',
            'mastery' => 0.85,
            'sessions_increment' => 1,
            'errors_increment' => 0,
        ]);

        // Candidate does not mutate idt_knowledge_map before accept.
        expect(KnowledgeMapEntry::query()->where('student_id', $studentId)->count())->toBe(0);

        $opAccept = (string) Str::uuid7();
        $accepted = $lifecycle->acceptCandidate($opAccept, $studentId, $candidate['observation_id'], 1);
        $replayed = $lifecycle->acceptCandidate($opAccept, $studentId, $candidate['observation_id'], 1);

        expect($accepted['state'])->toBe('accepted')
            ->and($replayed['replayed'])->toBeTrue();

        $kRow = KnowledgeMapEntry::query()->findOrFail($accepted['knowledge_entry_id']);
        expect($kRow->mastery)->toBe(0.85)
            ->and($kRow->sessions_count)->toBe(1)
            ->and($kRow->excluded_from_aggregate)->toBeFalse()
            ->and($kRow->source_school_id)->toBe($schoolA);

        // Viewer-only delete hides observation for viewer without excluding or tombstoning the owner knowledge row!
        $afterViewerDelete = $lifecycle->handleSourceDeleteOrWithdraw($candidate['observation_id'], 'viewer_deleted', viewerId: 'other-viewer');
        expect($afterViewerDelete['state'])->toBe('accepted')
            ->and($kRow->refresh()->excluded_from_aggregate)->toBeFalse()
            ->and($lifecycle->readAcceptedObservations($studentId, $studentId, 'school', $schoolA))->toHaveCount(1)
            ->and($lifecycle->readAcceptedObservations('other-viewer', $studentId, 'school', $schoolA))->toBe([]);

        // Source correction (rev-1 -> rev-2) suspends the rev-1 observation and excludes the row from ReadKnowledgeAggregate until replacement is confirmed.
        $suspended = $lifecycle->handleSourceCorrection($candidate['observation_id'], 'rev-2');
        expect($suspended['state'])->toBe('suspended')
            ->and($kRow->refresh()->excluded_from_aggregate)->toBeTrue()
            ->and(app(ReadKnowledgeAggregate::class)->forStudent($studentId)->topicCount)->toBe(0);

        // Legal hold on global delete excludes from aggregate and ordinary reads while preserving the evidence row (tombstoned_at === null).
        $held = $lifecycle->handleSourceDeleteOrWithdraw($candidate['observation_id'], 'globally_deleted', underLegalHold: true);
        expect($held['state'])->toBe('held_excluded')
            ->and($kRow->refresh()->excluded_from_aggregate)->toBeTrue()
            ->and($kRow->tombstoned_at)->toBeNull();
    });
});
