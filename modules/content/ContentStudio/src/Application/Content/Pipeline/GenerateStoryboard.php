<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class GenerateStoryboard
{
    public function __construct(
        private AgentTaskReader|false|null $tasks = null,
        private ContentScriptFromAiOutput|false|null $scriptOutput = null,
        private RequirePipelineActor|false|null $actors = null,
        private FireContentModuleEdge|false|null $edges = null,
    ) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.generatestoryboard.execute', 'content');
        $actorId = RuntimeOwnerAdmission::resolveCollaborator($this->actors, RequirePipelineActor::class)->resolve(actorId: $actorId);
        CntModule::query()->whereKey($moduleId)->firstOrFail();
        $script = CntScript::query()
            ->where('module_id', $moduleId)
            ->where('status', 'approved')
            ->orderByDesc('version')
            ->firstOrFail();

        if (! is_string($script->ai_task_id)) {
            throw new LogicException('Утверждённый сценарий должен ссылаться на ai_task_id.');
        }

        $output = RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->output(taskId: $script->ai_task_id);
        if ($output === null) {
            throw new LogicException('Output сценариста недоступен для раскадровки.');
        }

        $parsed = RuntimeOwnerAdmission::resolveCollaborator($this->scriptOutput, ContentScriptFromAiOutput::class)->parse(output: $output);

        $storyboard = VidStoryboard::query()->create([
            'module_id' => $moduleId,
            'script_id' => $script->id,
            'status' => 'draft',
            'approved_by' => null,
            'ai_task_id' => $script->ai_task_id,
        ]);

        foreach ($parsed['scenes'] as $scene) {
            VidScene::query()->create([
                'storyboard_id' => $storyboard->id,
                'sequence' => $scene['sequence'],
                'description' => $scene['description'],
                'duration_seconds' => $scene['duration_seconds'],
            ]);
        }

        $storyboard->update([
            'status' => 'approved',
            'approved_by' => $actorId,
        ]);

        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.storyboard', moduleId: $moduleId, actorId: $actorId);
    }
}
