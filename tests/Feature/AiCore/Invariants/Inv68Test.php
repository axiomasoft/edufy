<?php

declare(strict_types=1);

use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;

require_once __DIR__.'/interactive-support.php';

describe('AiCoreInvariants inv 68', function (): void {
    it('degrades visuals before audio and only by one adjacent step', function (): void {
        expect(interactiveLiveLadderViolations())->toBe([])
            ->and(RealtimeMediaMode::AudioOnly->rank())->toBe(0)
            ->and(RealtimeMediaMode::Hybrid->rank())->toBeGreaterThan(RealtimeMediaMode::AudioOnly->rank());
    });

    it('negative ritual: a jump that drops audio before the visual steps is a violation', function (): void {
        $violations = interactiveLadderViolations(edges: [
            ['name' => 'media.jump_audio', 'from' => RealtimeMediaMode::Hybrid->value, 'to' => RealtimeMediaMode::AudioOnly->value],
        ]);

        expect($violations)->toContain('media.jump_audio:jump', 'media.jump_audio:audio-before-visual');
    });
});
