<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Bridge;

use Illuminate\Database\UniqueConstraintViolationException;
use Messenger\Application\Bridge\BridgeInbox;
use Messenger\Contracts\Bridge\BridgeEventEnvelope;
use Messenger\Contracts\Bridge\BridgeEventIngestor;
use Messenger\Contracts\Bridge\BridgeIngestResult;

final readonly class BridgeInboxAdapter implements BridgeEventIngestor
{
    public function __construct(private BridgeInbox $inbox) {}

    public function ingest(BridgeEventEnvelope $envelope): BridgeIngestResult
    {
        $ingest = fn () => $this->inbox->ingest($envelope->eventId, $envelope->event, $envelope->subjectPublicId, $envelope->occurredAt, $envelope->scope);
        try {
            $row = $ingest();
        } catch (UniqueConstraintViolationException) {
            // A concurrent delivery committed after the inbox checked this event ID.
            $row = $ingest();
        }
        if ($row->event !== $envelope->event || $row->subject_public_id !== $envelope->subjectPublicId) {
            return BridgeIngestResult::Failed;
        }

        return BridgeIngestResult::from($row->status->value);
    }
}
