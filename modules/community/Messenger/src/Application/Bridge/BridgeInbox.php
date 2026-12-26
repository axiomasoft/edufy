<?php

declare(strict_types=1);

namespace Messenger\Application\Bridge;

use DateTimeImmutable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Messenger\Domain\Enums\BridgeEventStatus;
use Messenger\Domain\Models\BridgeEvent;

final readonly class BridgeInbox
{
    /** @var list<string> */
    private const KNOWN_SCOPES = ['contour:class', 'contour:school', 'group', 'direct'];

    public function ingest(
        string $eventId,
        string $event,
        string $subjectPublicId,
        DateTimeImmutable $occurredAt,
        string $scope,
    ): BridgeEvent {
        /** @var BridgeEvent|null $existing */
        RuntimeOwnerAdmission::requireFor('community.application.bridge.bridgeinbox.ingest', 'community');
        $existing = BridgeEvent::query()->find($eventId);

        if ($existing !== null) {
            return $existing;
        }

        $status = in_array($scope, self::KNOWN_SCOPES, true)
            ? BridgeEventStatus::Delivered
            : BridgeEventStatus::Skipped;

        return DB::transaction(function () use ($eventId, $event, $subjectPublicId, $occurredAt, $status): BridgeEvent {
            /** @var BridgeEvent|null $race */
            $race = BridgeEvent::query()->find($eventId);

            if ($race !== null) {
                return $race;
            }

            return BridgeEvent::query()->create([
                'event_id' => $eventId,
                'event' => $event,
                'subject_public_id' => $subjectPublicId,
                'occurred_at' => $occurredAt,
                'status' => $status,
                'processed_at' => now(),
                'created_at' => now(),
            ]);
        });
    }
}
