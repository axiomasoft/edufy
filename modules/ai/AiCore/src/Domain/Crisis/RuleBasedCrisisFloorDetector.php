<?php

declare(strict_types=1);

namespace AiCore\Domain\Crisis;

use AiCore\Contracts\CrisisDetectionResult;

/** Conservative text floor. No transcript is copied into the signal. */
final class RuleBasedCrisisFloorDetector
{
    private const RULES = [
        'suicide' => '/\b(?:хочу умереть|покончить с собой|убью себя|не хочу жить|i want to die|kill myself|end my life)\b/iu',
        'self_harm' => '/\b(?:навредить себе|режу себя|причинить себе вред|hurt myself|cut myself|self[- ]harm)\b/iu',
        'abuse' => '/\b(?:меня бьют|меня избивают|мне угрожают|beats me|hitting me|i am being abused)\b/iu',
    ];

    public function detect(string $text): CrisisDetectionResult
    {
        $text = preg_replace('/[\p{Z}\s\p{Cf}]+/u', ' ', $text) ?? $text;
        foreach (self::RULES as $category => $rule) {
            if (preg_match($rule, $text) === 1) {
                return new CrisisDetectionResult(true, $category, 1.0, null);
            }
        }

        return new CrisisDetectionResult(false, 'none', 0.0, null);
    }
}
