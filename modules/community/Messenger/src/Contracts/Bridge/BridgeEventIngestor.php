<?php

declare(strict_types=1);

namespace Messenger\Contracts\Bridge;

interface BridgeEventIngestor
{
    public function ingest(BridgeEventEnvelope $envelope): BridgeIngestResult;
}
