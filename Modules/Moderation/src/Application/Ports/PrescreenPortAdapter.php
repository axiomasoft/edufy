<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Enums\AgentCode;
use Billing\Contracts\EntitlementPort;
use Contingent\Contracts\PrescreenPort;
use Illuminate\Support\Str;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use Throwable;

final readonly class PrescreenPortAdapter implements PrescreenPort
{
    public function __construct(
        private AgentRunner $runner,
        private EntitlementPort $entitlements,
        private PrescreenVerdictExtractor $extractor,
    ) {}

    public function start(array $verification): array
    {
        $schoolId = $verification['school_id'] ?? null;
        if (! is_string($schoolId) || ! Str::isUuid($schoolId)) {
            return ['verdict' => 'hold', 'unconfigured' => true];
        }

        if (! $this->entitlements->isAgentEnabled(schoolId: $schoolId, agentCode: AgentCode::Moderation->value)) {
            return ['verdict' => 'hold', 'unconfigured' => true];
        }

        try {
            $input = ['verification' => $verification, 'prompt' => json_encode($verification, JSON_THROW_ON_ERROR)];
            $handle = $this->runner->run(request: new AgentRunRequest(
                agentCode: AgentCode::Moderation->value,
                schoolId: $schoolId,
                input: $input,
                subjectType: 'vetting',
                subjectId: is_string($verification['id'] ?? null) ? $verification['id'] : null,
                initiatedBy: null,
            ));
            $output = $this->extractor->extract(taskId: $handle->taskId, input: $input);
            $verdict = $output['verdict'] ?? 'hold';
            if (! in_array($verdict, ['allow', 'hold', 'reject'], true)) {
                $verdict = 'hold';
            }
            if ($verdict === 'hold' && (! is_string($output['case_id'] ?? null) || $output['case_id'] === '')) {
                return ['verdict' => 'hold', 'unconfigured' => true, 'request_id' => $output['request_id'] ?? (string) Str::uuid7()];
            }

            $result = [
                'verdict' => $verdict,
                'request_id' => $output['request_id'] ?? (string) Str::uuid7(),
                'task_id' => $handle->taskId,
            ];
            if (isset($output['case_id'])) {
                $result['case_id'] = $output['case_id'];
            }
            if (isset($output['content_out'])) {
                $result['content_out'] = $output['content_out'];
            }
            if (isset($output['reasons'])) {
                $result['reasons'] = $output['reasons'];
            }

            return $result;
        } catch (Throwable) {
            return ['verdict' => 'hold', 'unconfigured' => true];
        }
    }
}
