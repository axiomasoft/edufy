<?php

declare(strict_types=1);

namespace App\Workspace;

use InvalidArgumentException;

/**
 * Canonical S5 LearningContext validation and normalization at the Student BFF boundary.
 * Enforces version=1, modes explain|guide|check|practice (refusing full_solution),
 * trimmed UTF-8 strings within 1..4000 (goal) and 0..4000 (checkpoint, next_step) Unicode code points,
 * and rejects any extra mastery/confidence/role/grant/instruction fields.
 */
final readonly class LearningContextPayload
{
    public const ALLOWED_MODES = ['explain', 'guide', 'check', 'practice'];

    public const MAX_CODE_POINTS = 4000;

    public function __construct(
        public string $goal,
        public string $mode,
        public ?string $checkpoint,
        public ?string $nextStep,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowedEnvelopeKeys
     */
    public static function fromInput(array $input, array $allowedEnvelopeKeys): self
    {
        $extraKeys = array_diff(array_keys($input), $allowedEnvelopeKeys);
        if ($extraKeys !== []) {
            throw new InvalidArgumentException('unexpected_fields');
        }

        $goal = self::normalizeRequiredText($input['goal'] ?? null, 'goal');
        $mode = $input['mode'] ?? null;
        if (! is_string($mode) || ! in_array($mode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException('invalid_assistance_mode');
        }

        $checkpoint = self::normalizeOptionalText($input['checkpoint'] ?? null, 'checkpoint');
        $nextStep = self::normalizeOptionalText($input['next_step'] ?? null, 'next_step');

        return new self($goal, $mode, $checkpoint, $nextStep);
    }

    public function toArray(): array
    {
        return [
            'version' => 1,
            'goal' => $this->goal,
            'mode' => $this->mode,
            'checkpoint' => $this->checkpoint,
            'next_step' => $this->nextStep,
        ];
    }

    public function equals(array $other): bool
    {
        return ($other['version'] ?? 1) === 1
            && ($other['goal'] ?? null) === $this->goal
            && ($other['mode'] ?? null) === $this->mode
            && ($other['checkpoint'] ?? null) === $this->checkpoint
            && ($other['next_step'] ?? null) === $this->nextStep;
    }

    public function digestWithBinding(string $schoolId, string $topicId, ?string $moduleId, string $selectionRevision): string
    {
        return hash('sha256', json_encode([
            'school_id' => $schoolId,
            'topic_id' => $topicId,
            'module_id' => $moduleId,
            'selection_revision' => $selectionRevision,
            'context' => $this->toArray(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public static function normalizeRequiredText(mixed $value, string $field, int $maxCodePoints = self::MAX_CODE_POINTS): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidArgumentException("invalid_{$field}_encoding");
        }
        $trimmed = trim($value);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < 1 || $length > $maxCodePoints) {
            throw new InvalidArgumentException("invalid_{$field}_length");
        }

        return $trimmed;
    }

    public static function normalizeOptionalText(mixed $value, string $field, int $maxCodePoints = self::MAX_CODE_POINTS): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidArgumentException("invalid_{$field}_encoding");
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length > $maxCodePoints) {
            throw new InvalidArgumentException("invalid_{$field}_length");
        }

        return $trimmed;
    }
}
