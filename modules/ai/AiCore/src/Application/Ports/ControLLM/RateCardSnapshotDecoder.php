<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use DateTimeImmutable;

/** Pure snapshot decoder helper avoiding Application -> Infrastructure references. */
final class RateCardSnapshotDecoder
{
    public static function snapshot(array $signed): RateCardSnapshot
    {
        $w = json_decode($signed['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);

        return new RateCardSnapshot(
            cardId: $w['slug'],
            issuer: $signed['issuer_id'],
            keyId: $w['issuer_key_id'],
            validFrom: new DateTimeImmutable($w['valid_from']),
            validUntil: new DateTimeImmutable($w['valid_until']),
            entry: RateCardEntry::fromSnapshotArray($w['entry'], $w['currency']),
            creditPolicy: CreditPolicy::fromArray($w['credit_policy']),
            version: $w['version'],
            boundEvidence: $w['bound_evidence'],
        );
    }
}
