<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class StartDictation
{
    public function __construct(
        private VoiceSessionPort|false|null $voice = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(
        string $schoolId,
        string $sessionId,
        string $studentId,
        ?string $topicId = null,
        ?string $moduleId = null,
    ): VoiceSessionHandle {
        RuntimeOwnerAdmission::requireFor('ai.application.dictation.startdictation.execute', 'ai');
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        $session = AiSession::query()->whereKey($sessionId)->where('student_id', $studentId)->firstOrFail();
        $handle = RuntimeOwnerAdmission::resolveCollaborator($this->voice, VoiceSessionPort::class)->open(new VoiceSessionRequest(
            sessionId: $sessionId,
            studentId: $studentId,
            topicId: $topicId,
            moduleId: $moduleId,
        ));

        $session->update([
            'external_session_id' => $handle->externalSessionId,
        ]);

        return $handle;
    }
}
