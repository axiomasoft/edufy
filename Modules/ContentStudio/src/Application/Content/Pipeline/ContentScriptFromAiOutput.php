<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use LogicException;

final readonly class ContentScriptFromAiOutput
{
    /**
     * @param  array<string, mixed>  $output
     * @return array{visual_stream: string, audio_stream: string, scenes: list<array{sequence: int, description: string, duration_seconds: int}>}
     */
    public function parse(array $output): array
    {
        $visual = $output['visual_stream'] ?? null;
        $audio = $output['audio_stream'] ?? null;
        if (! is_string($visual) || $visual === '' || ! is_string($audio) || $audio === '') {
            throw new LogicException('Выход сценариста должен содержать непустые visual_stream и audio_stream.');
        }

        $rawScenes = $output['scenes'] ?? null;
        if (! is_array($rawScenes) || $rawScenes === []) {
            throw new LogicException('Выход сценариста должен содержать хотя бы одну сцену.');
        }

        $scenes = [];
        foreach ($rawScenes as $scene) {
            if (! is_array($scene)) {
                throw new LogicException('Сцена сценариста должна быть объектом.');
            }
            $sequence = $scene['sequence'] ?? null;
            $description = $scene['description'] ?? null;
            $duration = $scene['duration_seconds'] ?? null;
            if (! is_int($sequence) || ! is_string($description) || $description === '' || ! is_int($duration) || $duration <= 0) {
                throw new LogicException('Сцена сценариста должна содержать sequence, description и duration_seconds > 0.');
            }
            $scenes[] = [
                'sequence' => $sequence,
                'description' => $description,
                'duration_seconds' => $duration,
            ];
        }

        return [
            'visual_stream' => $visual,
            'audio_stream' => $audio,
            'scenes' => $scenes,
        ];
    }
}
