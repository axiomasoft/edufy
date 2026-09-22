<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Events\AiSessionStarted;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use ContentStudio\Contracts\PublishedModuleReader;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Validation\ValidationException;
use LogicException;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class StartSession
{
    public function __construct(
        private ConsentService $consents,
        private SchoolMembershipReader $memberships,
        private TopicResolutionPort $topics,
        private PublishedModuleReader $modules,
        private StateMachinePort $machines,
        private EventBus $events,
        private EventRegistry $eventRegistry,
        private TenantContext $tenant,
        private AiDisclosureService $disclosure,
        private ResolveStartMode $mediaMode,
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
        $this->tenant->assertSchool($schoolId);
        if (! $this->memberships->inSchool(userId: $studentId, schoolId: $schoolId)->student) {
            throw ValidationException::withMessages(['student_id' => ['Ученик не состоит в выбранной школе.']]);
        }

        $consent = $this->consents->current(
            studentId: $studentId,
            type: 'personal_data',
            scope: ConsentScope::School,
            schoolId: $schoolId,
        );
        if ($consent === null || ! $consent->granted) {
            throw ValidationException::withMessages(['consent' => ['Для интерактивной сессии требуется действующее базовое согласие.']]);
        }

        $topicId = null;
        if ($topicKey !== null) {
            $topicId = $this->topics->resolveByKey(topicKey: $topicKey)?->id;
            if ($topicId === null) {
                throw ValidationException::withMessages(['topic_key' => ['Активная тема не найдена.']]);
            }
        }

        if ($contentModuleId !== null && ! $this->modules->isPublished(moduleId: $contentModuleId)) {
            throw ValidationException::withMessages(['content_module_id' => ['Интерактив доступен только для опубликованного модуля.']]);
        }

        if ($topicId === null && $contentModuleId === null) {
            throw ValidationException::withMessages(['context' => ['Нужна тема или опубликованный модуль курса.']]);
        }

        return $this->machines->create(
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
            'realtime_media_mode' => $this->mediaMode->execute(
                studentId: $studentId,
                schoolId: $schoolId,
                topicId: is_string($payload['kb_topic_id'] ?? null) ? $payload['kb_topic_id'] : null,
            )->value,
            'started_at' => now(),
            'disclosure_shown_at' => [],
        ]);
        $this->disclosure->recordInitial($session);
        $this->events->publish(new AiSessionStarted(
            tenant: $this->tenant,
            registry: $this->eventRegistry,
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
