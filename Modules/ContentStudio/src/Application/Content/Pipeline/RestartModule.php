<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Domain\Content\Models\CntScript;

final readonly class RestartModule
{
    public function __construct(
        private SelectTemplate $selectTemplate,
        private FireContentModuleEdge $edges,
    ) {}

    /** @param array<string, string> $scopeIds */
    public function execute(string $moduleId, string $courseId, array $scopeIds, ?string $actorId = null): string
    {
        $latest = CntScript::query()->where('module_id', $moduleId)->orderByDesc('version')->first();
        $nextVersion = $latest === null ? 1 : $latest->version + 1;
        $template = $this->selectTemplate->execute(courseId: $courseId, moduleId: $moduleId, scopeIds: $scopeIds);

        CntScript::query()->create([
            'module_id' => $moduleId,
            'template_id' => $template->id,
            'version' => $nextVersion,
            'visual_stream' => 'visual-restart',
            'audio_stream' => 'audio-restart',
            'status' => 'draft',
        ]);

        return $this->edges->execute(edge: 'module.restart', moduleId: $moduleId, actorId: $actorId);
    }
}
