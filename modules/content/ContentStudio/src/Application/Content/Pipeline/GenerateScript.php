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
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.generatescript.execute');
        $actorId = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->actors, \ContentStudio\Application\Content\Pipeline\RequirePipelineActor::class)->resolve(actorId: $actorId);
        $module = CntModule::query()->whereKey($moduleId)->firstOrFail();
        $template = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->selectTemplate, \ContentStudio\Application\Content\Pipeline\SelectTemplate::class)->execute(courseId: $module->course_id, moduleId: $moduleId, scopeIds: $scopeIds);

        $taskId = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->runAgent(
            agentCode: AgentCode::ContentScriptWriter,
            schoolId: $schoolId,
            subjectType: 'cnt_modules',
            subjectId: $moduleId,
            input: ['prompt' => 'script:'.$moduleId],
            actorId: $actorId,
        );

        if (! \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->isAttested(taskId: $taskId)) {
            throw new LogicException('Прогон сценариста должен завершиться до сохранения сценария.');
        }

        $output = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->output(taskId: $taskId);
        if ($output === null) {
            throw new LogicException('Прогон сценариста не вернул output.');
        }

        $parsed = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->scriptOutput, \ContentStudio\Application\Content\Pipeline\ContentScriptFromAiOutput::class)->parse(output: $output);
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

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(edge: 'module.script', moduleId: $moduleId, actorId: $actorId);
    }
}
