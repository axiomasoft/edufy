<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Contracts\PublishedModuleReader;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Events\AiSessionStarted;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use Illuminate\Validation\ValidationException;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class StartSession
{
    public function __construct(
        private InteractiveConsentGate|false|null $consentGate = null,
        private SchoolMembershipReader|false|null $memberships = null,
        private TopicResolutionPort|false|null $topics = null,
        private PublishedModuleReader|false|null $modules = null,
        private StateMachinePort|false|null $machines = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $eventRegistry = null,
        private TenantContext|false|null $tenant = null,
        private AiDisclosureService|false|null $disclosure = null,
        private ResolveStartMode|false|null $mediaMode = null,
    ) {}

    public function execute(
        string $studentId,
        string $schoolId,
        ?string $topicKey = null,
        ?string $contentModuleId = null,
        ?string $disciplineId = null,
        ?string $classId = null,
        ?string $actorId = null,
    ): string {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.startsession.execute');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \AiCore\Application\Ports\Identity\SchoolMembershipReader::class)->inSchool(userId: $studentId, schoolId: $schoolId)->student) {
            throw ValidationException::withMessages(['student_id' => ['Ученик не состоит в выбранной школе.']]);
        }

        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consentGate, \AiCore\Application\Interactive\Consent\InteractiveConsentGate::class)->assertBaseConsent(studentId: $studentId, schoolId: $schoolId);

        $topicId = null;
        if ($topicKey !== null) {
            $topicId = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->topics, \AiCore\Contracts\TopicResolutionPort::class)->resolveByKey(topicKey: $topicKey)?->id;
            if ($topicId === null) {
                throw ValidationException::withMessages(['topic_key' => ['Активная тема не найдена.']]);
            }
        }

        if ($contentModuleId !== null && ! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->modules, \AiCore\Contracts\PublishedModuleReader::class)->isPublished(moduleId: $contentModuleId)) {
            throw ValidationException::withMessages(['content_module_id' => ['Интерактив доступен только для опубликованного модуля.']]);
        }

        if ($topicId === null && $contentModuleId === null) {
            throw ValidationException::withMessages(['context' => ['Нужна тема или опубликованный модуль курса.']]);
        }

        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(
            edge: 'session.start',
            subjectType: 'ai_session',
            payload: [
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'class_id' => $classId,
                'discipline_id' => $disciplineId,
                'kb_topic_id' => $topicId,
                'cnt_module_id' => $contentModuleId,
            ],
            actorId: $actorId,
        );
    }

    /** @param array<string, mixed> $payload */
    public function createFromTransition(array $payload, ?string $actorId): string
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.startsession.createFromTransition');
        if (! $this->invokedByStart()) {
            throw new LogicException('Сессия создаётся только через StartSession.');
        }

        $studentId = $payload['student_id'] ?? null;
        $schoolId = $payload['school_id'] ?? null;
        if (! is_string($studentId) || ! is_string($schoolId)) {
            throw new LogicException('Старт сессии требует student_id и school_id.');
        }

        $session = AiSession::query()->create([
            ...$payload,
            'status' => AiSessionStatus::Active->value,
            'realtime_media_mode' => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->mediaMode, \AiCore\Application\Interactive\Media\ResolveStartMode::class)->execute(
                studentId: $studentId,
                schoolId: $schoolId,
                topicId: is_string($payload['kb_topic_id'] ?? null) ? $payload['kb_topic_id'] : null,
            )->value,
            'started_at' => now(),
            'disclosure_shown_at' => [],
        ]);
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->disclosure, \AiCore\Domain\Sessions\Services\AiDisclosureService::class)->recordInitial($session);
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new AiSessionStarted(
            tenant: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->eventRegistry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: ['session_id' => $session->id, 'student_id' => $session->student_id],
            actor: $actorId === null ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId],
        ));

        $id = $session->getKey();
        if (! is_string($id)) {
            throw new LogicException('AiSession identifier must be a UUID string.');
        }

        return $id;
    }

    public function invokedByStart(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === self::class && $frame['function'] === 'execute') {
                return true;
            }
        }

        return false;
    }
}
