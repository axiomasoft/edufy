<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;

/** Application port for decoding and signing ControLlm rate card snapshots. */
interface RateCardSnapshotPort
{
    public static function decodeSnapshot(array $signed): RateCardSnapshot;

    public function nativeSignature(RateCardSnapshot $snapshot, string $issuedAt): SignedRateCardSnapshot;
}
