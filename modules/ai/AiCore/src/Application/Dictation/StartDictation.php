<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
        $handle = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->voice, \AiCore\Contracts\VoiceSessionPort::class)->open(new VoiceSessionRequest(
            sessionId: $sessionId,
            studentId: $studentId,
            topicId: $topicId,
            moduleId: $moduleId,
        ));

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.dictation.startdictation.execute');
        AiSession::query()->whereKey($sessionId)->update([
            'external_session_id' => $handle->externalSessionId,
        ]);

        return $handle;
    }
}
