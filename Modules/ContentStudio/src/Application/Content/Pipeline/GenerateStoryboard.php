<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use AiCore\Contracts\AgentTaskReader;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use LogicException;

final readonly class GenerateStoryboard
{
    public function __construct(
        private AgentTaskReader $tasks,
        private ContentScriptFromAiOutput $scriptOutput,
        private RequirePipelineActor $actors,
        private FireContentModuleEdge $edges,
    ) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        $actorId = $this->actors->resolve(actorId: $actorId);
        CntModule::query()->whereKey($moduleId)->firstOrFail();
        $script = CntScript::query()
            ->where('module_id', $moduleId)
            ->where('status', 'approved')
            ->orderByDesc('version')
            ->firstOrFail();

        if (! is_string($script->ai_task_id)) {
            throw new LogicException('Утверждённый сценарий должен ссылаться на ai_task_id.');
        }

        $output = $this->tasks->output(taskId: $script->ai_task_id);
        if ($output === null) {
            throw new LogicException('Output сценариста недоступен для раскадровки.');
        }

        $parsed = $this->scriptOutput->parse(output: $output);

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

        return $this->edges->execute(edge: 'module.storyboard', moduleId: $moduleId, actorId: $actorId);
    }
}
