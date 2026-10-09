<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Illuminate\Validation\ValidationException;

final readonly class RecordVlmResult
{
    public function __construct(private SocraticOutputGuard|false|null $guard = null) {}

    /** @param array<string, mixed> $hint */
    public function execute(
        string $sessionId,
        string $imageHash,
        VlmTriggerType $trigger,
        array $hint,
        ?int $latencyMs = null,
        ?float $confidence = null,
    ): AiVlmResult {
        if (preg_match('/^[a-f0-9]{64}$/D', $imageHash) !== 1) {
            throw ValidationException::withMessages(['image_hash' => ['Требуется SHA-256 без содержимого изображения.']]);
        }

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.recordvlmresult.execute');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if ($session->status !== AiSessionStatus::Active) {
            throw ValidationException::withMessages(['session' => ['VLM-хинт принимается только в активной сессии.']]);
        }

        $guarded = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->guard, \AiCore\Domain\Sessions\Guards\SocraticOutputGuard::class)->guard(output: $hint);
        $message = $guarded['output']['message'] ?? $guarded['output']['hint'] ?? null;

        return AiVlmResult::query()->create([
            'ai_session_id' => $sessionId,
            'triggered_at' => now(),
            'trigger_type' => $trigger,
            'image_hash' => $imageHash,
            'recognized_text' => null,
            'current_step' => is_string($message) ? $message : null,
            'hint_type' => 'guidance',
            'pedagogy_tag' => $guarded['hit'] ? 'socratic_guard_hit' : 'socratic_hint',
            'vlm_confidence' => $confidence,
            'vlm_latency_ms' => $latencyMs,
            'raw_response' => null,
        ]);
    }
}
