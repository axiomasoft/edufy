<?php

declare(strict_types=1);

require_once __DIR__.'/interactive-support.php';

describe('AiCoreInvariants inv 73', function (): void {
    it('has no interactive path that generates a new video sequence', function (): void {
        expect(interactiveVideoGenerationHits())->toBe([]);
    });

    it('negative ritual: a custom video-generation call is detected', function (): void {
        $source = 'app(ContentVideoGen::class)->render(); VidGenerationJob::dispatch();';

        expect(interactiveVideoGenerationHitsInSource(sources: $source))
            ->toContain('ContentVideoGen', 'VidGenerationJob');
    });
});
