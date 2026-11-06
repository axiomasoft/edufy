<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Domain\Knowledge\Enums\KbSourceType;

final readonly class KbSourceLegalPolicy
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function approve(?string $actorId, array $snapshot, array $payload): bool
    {
        if (! $this->hasReviewMetadata($payload)) {
            return false;
        }

        $sourceType = $this->sourceType($snapshot);
        if (! in_array($sourceType, [KbSourceType::SovietTextbook, KbSourceType::ModernTextbook, KbSourceType::Hybrid], true)) {
            return true;
        }

        return $this->hasRightsBasis($snapshot, $payload);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function reject(?string $actorId, array $snapshot, array $payload): bool
    {
        return $this->hasReviewMetadata($payload);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function submit(?string $actorId, array $snapshot, array $payload): bool
    {
        return $actorId !== null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function reopen(?string $actorId, array $snapshot, array $payload): bool
    {
        return $actorId !== null;
    }

    /** @param array<string, mixed> $payload */
    private function hasReviewMetadata(array $payload): bool
    {
        return is_string($payload['legal_reviewed_by'] ?? null)
            && $payload['legal_reviewed_by'] !== ''
            && is_string($payload['legal_review_notes'] ?? null)
            && $payload['legal_review_notes'] !== ''
            && ($payload['legal_reviewed_at'] ?? null) !== null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function hasRightsBasis(array $snapshot, array $payload = []): bool
    {
        foreach (['public_domain_basis', 'license_basis'] as $field) {
            // Omission retains the stored basis. An explicit clear must never fall back to it.
            $value = array_key_exists($field, $payload) ? $payload[$field] : ($snapshot[$field] ?? null);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $snapshot */
    private function sourceType(array $snapshot): KbSourceType
    {
        $value = $snapshot['source_type'];

        if ($value instanceof KbSourceType) {
            return $value;
        }
        if (! is_string($value)) {
            throw new \LogicException('KB source type must be a string or KbSourceType.');
        }

        return KbSourceType::from($value);
    }
}
