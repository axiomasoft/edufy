<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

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
        TenantKey::assertColumn(OwnerAdmission::resolve($this->tenant, TenantContext::class), $schoolId);
        $handle = OwnerAdmission::resolve($this->voice, VoiceSessionPort::class)->open(new VoiceSessionRequest(
            sessionId: $sessionId,
            studentId: $studentId,
            topicId: $topicId,
            moduleId: $moduleId,
        ));

        OwnerAdmission::require('ai.application.dictation.startdictation.execute');
        AiSession::query()->whereKey($sessionId)->update([
            'external_session_id' => $handle->externalSessionId,
        ]);

        return $handle;
    }
}
