<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class VoiceSessionHandle
{
    /**
     * @param  array{schema: string, session_id: string, student_id: string, topic_id: ?string, module_id: ?string}  $hostContext
     */
    public function __construct(
        public string $externalSessionId,
        public array $hostContext,
    ) {}
}
