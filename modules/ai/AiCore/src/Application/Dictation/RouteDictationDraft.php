<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Domain\Enums\AgentCode;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class RouteDictationDraft
{
    public function __construct(
        private VoiceSessionPort|false|null $voice = null,
        private AgentRunner|false|null $runner = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(
        VoiceSessionHandle $handle,
        string $transcript,
        string $schoolId,
        string $teacherId,
        ?string $studentId = null,
    ): string {
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        RuntimeOwnerAdmission::resolveCollaborator($this->voice, VoiceSessionPort::class)->close($handle);

        $result = RuntimeOwnerAdmission::resolveCollaborator($this->runner, AgentRunner::class)->run(new AgentRunRequest(
            agentCode: AgentCode::ReportDictation->value,
            schoolId: $schoolId,
            input: [
                'transcript' => $transcript,
                'student_id' => $studentId,
            ],
            initiatedBy: $teacherId,
            externalSessionId: $handle->externalSessionId,
        ));

        return $result->taskId;
    }
}
