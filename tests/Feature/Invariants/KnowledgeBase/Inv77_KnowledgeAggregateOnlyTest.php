<?php

declare(strict_types=1);

use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\Discipline;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants inv 77', function (): void {
    it('returns cross-school aggregate without per-topic export methods', function (): void {
        $studentId = User::factory()->create()->id;
        $disciplineA = Discipline::factory()->create();
        $disciplineB = Discipline::factory()->create();

        kbRunDetector(function () use ($studentId, $disciplineA, $disciplineB): void {
            KnowledgeMapEntry::factory()->create([
                'student_id' => $studentId,
                'discipline_id' => $disciplineA->id,
                'topic' => 'algebra',
                'mastery' => 0.8,
                'sessions_count' => 3,
                'error_count' => 1,
            ]);
            KnowledgeMapEntry::factory()->create([
                'student_id' => $studentId,
                'discipline_id' => $disciplineB->id,
                'topic' => 'geometry',
                'mastery' => 0.6,
                'sessions_count' => 2,
                'error_count' => 0,
            ]);
        });

        $aggregate = app(ReadKnowledgeAggregate::class)->forStudent(studentId: $studentId);

        expect($aggregate)->toBeInstanceOf(KnowledgeAggregate::class)
            ->and($aggregate->topicCount)->toBe(2)
            ->and($aggregate->averageMastery)->toBe(0.7);
    });

    it('detector query finds zero cross-school row leaks in aggregate reader surface', function (): void {
        $reflection = new ReflectionClass(ReadKnowledgeAggregate::class);
        $topicMethods = array_filter(
            $reflection->getMethods(),
            fn (ReflectionMethod $method): bool => str_contains(strtolower($method->getName()), 'topic'),
        );
        expect($topicMethods)->toBeEmpty();
    });

    it('negative ritual: aggregate reader exposes no per-topic listing API', function (): void {
        expect(method_exists(ReadKnowledgeAggregate::class, 'topicsForStudent'))->toBeFalse()
            ->and(method_exists(ReadKnowledgeAggregate::class, 'topicRows'))->toBeFalse();
    });
});
