<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Ai\AgentCode;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class GenerateScript
{
    public function __construct(
        private SelectTemplate|false|null $selectTemplate = null,
        private AgentRunnerGateway|false|null $agentRunner = null,
        private AgentTaskReader|false|null $tasks = null,
        private ContentScriptFromAiOutput|false|null $scriptOutput = null,
        private RequirePipelineActor|false|null $actors = null,
        private FireContentModuleEdge|false|null $edges = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.generatescript.execute', 'content');
        $actorId = RuntimeOwnerAdmission::resolveCollaborator($this->actors, RequirePipelineActor::class)->resolve(actorId: $actorId);
        $module = CntModule::query()->whereKey($moduleId)->firstOrFail();
        $template = RuntimeOwnerAdmission::resolveCollaborator($this->selectTemplate, SelectTemplate::class)->execute(courseId: $module->course_id, moduleId: $moduleId, scopeIds: $scopeIds);

        $taskId = RuntimeOwnerAdmission::resolveCollaborator($this->agentRunner, AgentRunnerGateway::class)->runAgent(
            agentCode: AgentCode::ContentScriptWriter,
            schoolId: $schoolId,
            subjectType: 'cnt_modules',
            subjectId: $moduleId,
            input: ['prompt' => 'script:'.$moduleId],
            actorId: $actorId,
        );

        if (! RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->isAttested(taskId: $taskId)) {
            throw new LogicException('Прогон сценариста должен завершиться до сохранения сценария.');
        }

        $output = RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->output(taskId: $taskId);
        if ($output === null) {
            throw new LogicException('Прогон сценариста не вернул output.');
        }

        $parsed = RuntimeOwnerAdmission::resolveCollaborator($this->scriptOutput, ContentScriptFromAiOutput::class)->parse(output: $output);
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

        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.script', moduleId: $moduleId, actorId: $actorId);
    }
}
