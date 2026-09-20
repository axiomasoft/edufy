<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class GenerationRequest
{
    /**
     * @param  array<string, mixed>  $promptPayload  Methodology text and scene directives only — no person identifiers.
     */
    public function __construct(
        public string $moduleId,
        public ?string $sceneId,
        public array $promptPayload,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'module_id' => $this->moduleId,
            'scene_id' => $this->sceneId,
            'prompt' => $this->promptPayload,
        ];
    }
}
