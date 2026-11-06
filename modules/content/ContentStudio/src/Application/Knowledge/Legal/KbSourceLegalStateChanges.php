<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use Illuminate\Support\Carbon;

final readonly class KbSourceLegalStateChanges
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(string $target, array $payload): array
    {
        $changes = ['legal_status' => $target];

        if (in_array($target, [KbLegalStatus::Approved->value, KbLegalStatus::Rejected->value], true)) {
            $changes['legal_reviewed_by'] = $this->requiredString($payload, 'legal_reviewed_by');
            $changes['legal_reviewed_at'] = $this->reviewedAt($payload['legal_reviewed_at'] ?? null);
            $changes['legal_review_notes'] = $this->requiredString($payload, 'legal_review_notes');
        }

        if ($target === KbLegalStatus::Approved->value) {
            foreach (['public_domain_basis', 'license_basis'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $changes[$field] = $this->nullableString($payload[$field]);
                }
            }
        }

        if ($target === KbLegalStatus::LegalReviewPending->value && isset($payload['legal_review_notes']) && is_string($payload['legal_review_notes'])) {
            $changes['legal_review_notes'] = $payload['legal_review_notes'];
        }

        return $changes;
    }

    private function reviewedAt(mixed $value): Carbon
    {
        return $value instanceof Carbon ? $value : Carbon::parse(is_string($value) ? $value : now());
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @param array<string, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Expected a non-empty string for {$key}.");
        }

        return $value;
    }
}
