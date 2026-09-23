<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Domain\Enums\AgentCode;
use Platform\Contracts\TenantContext;

final readonly class RouteDictationDraft
{
    public function __construct(
        private VoiceSessionPort $voice,
        private AgentRunner $runner,
        private TenantContext $tenant,
    ) {}

    public function execute(
        VoiceSessionHandle $handle,
        string $transcript,
        string $schoolId,
        string $teacherId,
        ?string $studentId = null,
    ): string {
        $this->tenant->assertSchool($schoolId);
        $this->voice->close($handle);

        $result = $this->runner->run(new AgentRunRequest(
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
