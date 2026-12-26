<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLLM\Contracts\Data\CreditPolicy;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use DateTimeImmutable;

/** Pure snapshot decoder helper avoiding Application -> Infrastructure references. */
final class RateCardSnapshotDecoder
{
    public static function snapshot(array $signed): RateCardSnapshot
    {
        $w = json_decode($signed['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);

        return new RateCardSnapshot(
            $w['slug'],
            $signed['issuer_id'],
            $w['issuer_key_id'],
            new DateTimeImmutable($w['valid_from']),
            new DateTimeImmutable($w['valid_until']),
            entry: RateCardEntry::fromSnapshotArray($w['entry'], $w['currency']),
            creditPolicy: CreditPolicy::fromArray($w['credit_policy']),
            version: $w['version'],
            boundEvidence: $w['bound_evidence'],
        );
    }
}
