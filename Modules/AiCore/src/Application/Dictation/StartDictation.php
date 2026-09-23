<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use Platform\Contracts\TenantContext;

final readonly class StartDictation
{
    public function __construct(
        private VoiceSessionPort $voice,
        private TenantContext $tenant,
    ) {}

    public function execute(
        string $schoolId,
        string $sessionId,
        string $studentId,
        ?string $topicId = null,
        ?string $moduleId = null,
    ): VoiceSessionHandle {
        $this->tenant->assertSchool($schoolId);
        $handle = $this->voice->open(new VoiceSessionRequest(
            sessionId: $sessionId,
            studentId: $studentId,
            topicId: $topicId,
            moduleId: $moduleId,
        ));

        AiSession::query()->whereKey($sessionId)->update([
            'external_session_id' => $handle->externalSessionId,
        ]);

        return $handle;
    }
}
