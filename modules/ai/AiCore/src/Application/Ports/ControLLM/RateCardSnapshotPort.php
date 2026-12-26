<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\SignedRateCardSnapshot;

/** Application port for decoding and signing ControLLM rate card snapshots. */
interface RateCardSnapshotPort
{
    public static function decodeSnapshot(array $signed): RateCardSnapshot;

    public function nativeSignature(RateCardSnapshot $snapshot, string $issuedAt): SignedRateCardSnapshot;
}
