<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;

final readonly class KbPrescreenOutcome
{
    /** @param list<string>|null $reasons
     * @param  array<string, mixed>  $result
     */
    public function __construct(
        public string $verdict,
        public string $targetStatus,
        public ?string $heldId = null,
        public ?array $reasons = null,
        public bool $unconfigured = false,
        public ?KbPublicationBasis $basis = null,
        public array $result = [],
    ) {}

    /** @param array<string, mixed> $result */
    public static function pending(?KbPublicationBasis $basis = null, array $result = []): self
    {
        return new self(
            verdict: 'allow',
            targetStatus: KbEntryStatus::PendingModeration->value,
            basis: $basis,
            result: $result,
        );
    }

    /** @param list<string> $reasons */
    public static function reject(array $reasons, ?KbPublicationBasis $basis = null): self
    {
        return new self(
            verdict: 'reject',
            targetStatus: KbEntryStatus::Draft->value,
            reasons: $reasons,
            basis: $basis,
        );
    }

    public static function hold(?string $heldId, bool $unconfigured = false, ?KbPublicationBasis $basis = null): self
    {
        return new self(
            verdict: 'hold',
            targetStatus: KbEntryStatus::PendingModeration->value,
            heldId: $heldId,
            unconfigured: $unconfigured,
            basis: $basis,
        );
    }
}
