<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AgentCode;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use LogicException;

final readonly class GenerateScript
{
    public function __construct(
        private SelectTemplate $selectTemplate,
        private AgentRunnerGateway $agentRunner,
        private AgentTaskReader $tasks,
        private ContentScriptFromAiOutput $scriptOutput,
        private RequirePipelineActor $actors,
        private FireContentModuleEdge $edges,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): string
    {
        $actorId = $this->actors->resolve(actorId: $actorId);
        $module = CntModule::query()->whereKey($moduleId)->firstOrFail();
        $template = $this->selectTemplate->execute(courseId: $module->course_id, moduleId: $moduleId, scopeIds: $scopeIds);

        $taskId = $this->agentRunner->runAgent(
            agentCode: AgentCode::ContentScriptWriter,
            schoolId: $schoolId,
            subjectType: 'cnt_modules',
            subjectId: $moduleId,
            input: ['prompt' => 'script:'.$moduleId],
            actorId: $actorId,
        );

        if (! $this->tasks->isAttested(taskId: $taskId)) {
            throw new LogicException('Прогон сценариста должен завершиться до сохранения сценария.');
        }

        $output = $this->tasks->output(taskId: $taskId);
        if ($output === null) {
            throw new LogicException('Прогон сценариста не вернул output.');
        }

        $parsed = $this->scriptOutput->parse(output: $output);
        $maxVersion = CntScript::query()->where('module_id', $moduleId)->max('version');
        if ($maxVersion !== null && ! is_int($maxVersion) && (! is_string($maxVersion) || ! ctype_digit($maxVersion))) {
            throw new LogicException('Script version aggregate must be an integer.');
        }
        $version = $maxVersion === null ? 1 : (int) $maxVersion + 1;

        $script = CntScript::query()->create([
            'module_id' => $moduleId,
            'template_id' => $template->id,
            'version' => $version,
            'visual_stream' => $parsed['visual_stream'],
            'audio_stream' => $parsed['audio_stream'],
            'status' => 'draft',
            'approved_by' => null,
            'ai_task_id' => $taskId,
        ]);

        $script->update([
            'status' => 'approved',
            'approved_by' => $actorId,
        ]);

        return $this->edges->execute(edge: 'module.script', moduleId: $moduleId, actorId: $actorId);
    }
}
