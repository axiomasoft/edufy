<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class VoiceSessionRequest
{
    public const SCHEMA = 'edufy.lesson@1';

    public function __construct(
        public string $sessionId,
        public string $studentId,
        public ?string $topicId = null,
        public ?string $moduleId = null,
        public string $serviceContext = 'school_lesson',
    ) {}

    /**
     * @return array{schema: string, session_id: string, student_id: string, topic_id: ?string, module_id: ?string}
     */
    public function hostContext(): array
    {
        return [
            'schema' => self::SCHEMA,
            'session_id' => $this->sessionId,
            'student_id' => $this->studentId,
            'topic_id' => $this->topicId,
            'module_id' => $this->moduleId,
        ];
    }
}
