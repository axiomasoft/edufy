<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Contracts\PublishedModuleReader;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Events\AiSessionStarted;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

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
        ?string $sessionId = null,
        ?string $startFingerprint = null,
    ): string {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.startsession.execute', 'ai');
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Session admission requires committed owner observations outside a database transaction.');
        }
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        if (! RuntimeOwnerAdmission::resolveCollaborator($this->memberships, SchoolMembershipReader::class)->inSchool(userId: $studentId, schoolId: $schoolId)->student) {
            throw ValidationException::withMessages(['student_id' => ['Ученик не состоит в выбранной школе.']]);
        }

        RuntimeOwnerAdmission::resolveCollaborator($this->consentGate, InteractiveConsentGate::class)->assertBaseConsent(studentId: $studentId, schoolId: $schoolId);

        $topicId = null;
        if ($topicKey !== null) {
            $topicId = RuntimeOwnerAdmission::resolveCollaborator($this->topics, TopicResolutionPort::class)->resolveByKey(topicKey: $topicKey)?->id;
            if ($topicId === null) {
                throw ValidationException::withMessages(['topic_key' => ['Активная тема не найдена.']]);
            }
        }

        if ($contentModuleId !== null && ! RuntimeOwnerAdmission::resolveCollaborator($this->modules, PublishedModuleReader::class)->isPublished(moduleId: $contentModuleId)) {
            throw ValidationException::withMessages(['content_module_id' => ['Интерактив доступен только для опубликованного модуля.']]);
        }

        if ($topicId === null && $contentModuleId === null) {
            throw ValidationException::withMessages(['context' => ['Нужна тема или опубликованный модуль курса.']]);
        }

        $mode = RuntimeOwnerAdmission::resolveCollaborator($this->mediaMode, ResolveStartMode::class)->execute(
            studentId: $studentId, schoolId: $schoolId, topicId: $topicId,
        );

        return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->create(
            edge: 'session.start',
            subjectType: 'ai_session',
            payload: [
                ...($sessionId === null ? [] : ['id' => $sessionId, 'start_fingerprint' => $startFingerprint]),
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'class_id' => $classId,
                'discipline_id' => $disciplineId,
                'kb_topic_id' => $topicId,
                'cnt_module_id' => $contentModuleId,
                'realtime_media_mode' => $mode->value,
            ],
            actorId: $actorId,
        );
    }

    /** @param array<string, mixed> $payload */
    public function createFromTransition(array $payload, ?string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.startsession.createFromTransition', 'ai');
        if (! $this->invokedByStart()) {
            throw new LogicException('Сессия создаётся только через StartSession.');
        }

        $studentId = $payload['student_id'] ?? null;
        $schoolId = $payload['school_id'] ?? null;
        if (! is_string($studentId) || ! is_string($schoolId)) {
            throw new LogicException('Старт сессии требует student_id и school_id.');
        }

        $mode = RealtimeMediaMode::tryFrom((string) ($payload['realtime_media_mode'] ?? ''));
        if ($mode === null) {
            throw new LogicException('Session start requires a prepared media mode.');
        }

        $session = AiSession::query()->create([
            ...$payload,
            'initiated_by' => $actorId,
            'status' => AiSessionStatus::Active->value,
            'realtime_media_mode' => $mode->value,
            'started_at' => now(),
            'disclosure_shown_at' => [],
        ]);
        RuntimeOwnerAdmission::resolveCollaborator($this->disclosure, AiDisclosureService::class)->recordInitial($session);
        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new AiSessionStarted(
            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
            registry: RuntimeOwnerAdmission::resolveCollaborator($this->eventRegistry, EventRegistry::class),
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
