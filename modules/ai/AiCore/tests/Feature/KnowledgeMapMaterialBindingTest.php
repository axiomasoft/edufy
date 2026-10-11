<?php

declare(strict_types=1);

require_once __DIR__.'/Lifecycle/support.php';

use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\Discipline;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
    $this->student = User::factory()->create();
    $this->discipline = Discipline::factory()->create();
    $this->catalogTopic = KbTopic::factory()->create([
        'topic_key' => 'homework-fractions',
        'is_active' => true,
    ]);

    $parent = User::factory()->create();
    ParentLink::query()->create([
        'parent_id' => $parent->id,
        'student_id' => $this->student->id,
        'relation' => 'parent',
        'is_primary' => true,
    ]);

    app(TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($parent): void {
        app(ConsentService::class)->grant(new ConsentRequest(
            actorId: $parent->id,
            studentId: $this->student->id,
            type: ConsentRevocationHandler::CONSENT_TYPE,
            scope: ConsentScope::Platform,
            schoolId: null,
            policyVersion: 'v1',
        ));
    });
});

it('resolves catalog topics by key through TopicResolutionPort', function (): void {
    $ref = app(TopicResolutionPort::class)->resolveByKey(topicKey: 'homework-fractions');

    expect($ref)->not->toBeNull()
        ->and($ref->id)->toBe($this->catalogTopic->id)
        ->and($ref->topicKey)->toBe('homework-fractions');
});

it('binds kb_topic_id when applyRunResult carries a catalog topic key', function (): void {
    $entry = app(UpdateKnowledgeMap::class)->applyRunResult(
        studentId: $this->student->id,
        disciplineId: $this->discipline->id,
        delta: new KnowledgeRunDelta(
            topic: 'fractions',
            subtopic: null,
            mastery: 0.5,
            catalogTopicKey: 'homework-fractions',
        ),
    );

    expect($entry->kbTopicId)->toBe($this->catalogTopic->id);
});

it('leaves kb_topic_id null when the catalog topic key is unknown', function (): void {
    $entry = app(UpdateKnowledgeMap::class)->applyRunResult(
        studentId: $this->student->id,
        disciplineId: $this->discipline->id,
        delta: new KnowledgeRunDelta(
            topic: 'fractions',
            subtopic: null,
            mastery: 0.5,
            catalogTopicKey: 'missing-topic',
        ),
    );

    expect($entry->kbTopicId)->toBeNull();
});

it('nulls kb_topic_id when the catalog topic row is deleted', function (): void {
    $entry = app(UpdateKnowledgeMap::class)->applyRunResult(
        studentId: $this->student->id,
        disciplineId: $this->discipline->id,
        delta: new KnowledgeRunDelta(
            topic: 'fractions',
            subtopic: null,
            mastery: 0.5,
            catalogTopicKey: 'homework-fractions',
        ),
    );

    $this->catalogTopic->delete();

    expect(KnowledgeMapEntry::query()->whereKey($entry->id)->value('kb_topic_id'))->toBeNull();
});
