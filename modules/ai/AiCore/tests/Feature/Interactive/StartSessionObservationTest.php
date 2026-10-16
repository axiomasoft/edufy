<?php

declare(strict_types=1);

use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform(['realtime_tutor.default_variant' => 'library_assist']);
    $this->school = SchoolRef::create()->id;
    $this->student = '01920000-0000-7000-8000-0000000000b1';
    $this->world = InteractiveWorld::bind();
    $this->world->enroll($this->school, $this->student);
    $this->world->consent($this->student, $this->student, $this->school, 'personal_data');
    $this->topic = $this->world->topic();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('observes current consent content and media outside FSM locks and commits the prepared mode', function (): void {
    $consents = Mockery::mock(ConsentService::class);
    $consents->shouldReceive('current')->andReturnUsing(function (...$args) {
        expect(DB::transactionLevel())->toBe(0);

        return $this->world->current(...$args);
    });
    app()->instance(ConsentService::class, $consents);
    $topics = Mockery::mock(TopicResolutionPort::class);
    $topics->shouldReceive('resolveByKey')->once()->andReturnUsing(function () {
        expect(DB::transactionLevel())->toBe(0);

        return $this->topic;
    });
    app()->instance(TopicResolutionPort::class, $topics);
    $avatars = Mockery::mock(AvatarAdapterCatalog::class);
    $avatars->shouldReceive('available')->once()->andReturnUsing(function (): bool {
        expect(DB::transactionLevel())->toBe(0);

        return false;
    });
    app()->instance(AvatarAdapterCatalog::class, $avatars);
    $library = Mockery::mock(LibrarySegmentPort::class);
    $library->shouldReceive('resolveForTopic')->once()->andReturnUsing(function () {
        expect(DB::transactionLevel())->toBe(0);

        return null;
    });
    app()->instance(LibrarySegmentPort::class, $library);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $id = app(StartSession::class)->execute($this->student, $this->school, $this->topic->topicKey, actorId: $this->student);
        $session = AiSession::query()->findOrFail($id);
        expect($session->realtime_media_mode->value)->toBe('audio_only')
            ->and($session->initiated_by)->toBe($this->student)->and($session->disclosure_shown_at)->toHaveCount(1);
    });
});

it('refuses a caller transaction before any owner observation or creation', function (): void {
    $consents = Mockery::mock(ConsentService::class);
    $consents->shouldNotReceive('current');
    app()->instance(ConsentService::class, $consents);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        expect(fn () => DB::transaction(fn () => app(StartSession::class)->execute(
            $this->student, $this->school, $this->topic->topicKey,
        )))->toThrow(LogicException::class, 'outside a database transaction');
        expect(AiSession::query()->count())->toBe(0);
    });
});

it('rolls back local creation after preparation and rejects forged direct FSM starts', function (): void {
    $events = Mockery::mock(EventBus::class);
    $events->shouldReceive('publish')->once()->andThrow(new RuntimeException('local event failure'));
    app()->instance(EventBus::class, $events);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        expect(fn () => app(StartSession::class)->execute($this->student, $this->school, $this->topic->topicKey))
            ->toThrow(RuntimeException::class, 'local event failure');
        expect(AiSession::query()->count())->toBe(0);
        expect(fn () => app(StateMachinePort::class)->create('session.start', 'ai_session', [
            'student_id' => $this->student, 'school_id' => $this->school, 'realtime_media_mode' => 'hybrid',
        ]))->toThrow(LogicException::class);
    });
});
