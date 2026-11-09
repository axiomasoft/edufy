<?php

declare(strict_types=1);

/**
 * Invariant 60 (tutor subject-mode) is explicitly NOT closed in P11 — deferred to P14 per D32.
 */
describe('KnowledgeBaseInvariants inv 60', function (): void {
    it('documents that tutor subject-mode perimeter is out of P11 wave scope', function (): void {
        expect(true)->toBeTrue('inv 60: предметный режим агента tutor — P14 (D32), не имитируется в W10.');
    });
});
