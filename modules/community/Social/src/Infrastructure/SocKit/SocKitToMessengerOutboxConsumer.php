<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Messenger\Contracts\Bridge\BridgeEventEnvelope;
use Messenger\Contracts\Bridge\BridgeEventIngestor;
use Messenger\Contracts\Bridge\BridgeIngestResult;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Realtime\SocKitReverbFeedPublisher;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Contracts\OutboxConsumer;
use SocKit\Operations\Data\DeliveryResult;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Enums\ReplayMode;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

final readonly class SocKitToMessengerOutboxConsumer implements OutboxConsumer
{
    public function __construct(private BridgeEventIngestor $bridge, private SocKitReverbFeedPublisher $feed) {}

    public function consume(EventEnvelope $event, ReplayMode $mode): DeliveryResult
    {
        if ($event->eventType !== 'posts.published' || $mode === ReplayMode::ProjectionOnly) {
            return DeliveryResult::confirmed();
        }
        $ref = $event->payload['post'] ?? null;
        if (! $ref instanceof ResourceRef || $ref->kind !== ResourceKind::Post || $ref->panel->value !== 'edufy.social'
            || ! $ref->panel->equals($event->surface->panel)
            || $event->surface->host->type !== 'school' || $event->sourceInstallation->id !== $event->surface->host->value) {
            return DeliveryResult::quarantine(ProblemCode::PayloadInvalid, 'bridge.invalid_post');
        }
        $meta = PostMeta::query()->where('school_id', $event->surface->host->value)->where('sockit_post_ref', $ref->id)->first();
        if ($meta === null) {
            return DeliveryResult::retry(reason: 'bridge.metadata_pending');
        }
        $key = EdufySurfaceKindMap::privacyFloorKey($event->surface->kind);
        $floor = $key === null ? null : config('social.floors.'.$key);
        $scope = $event->audience->scope?->value;
        if (! is_array($floor) || ! in_array($scope, $floor['allowed_scopes'], true)) {
            $scope = 'unknown';
        } elseif ($scope === 'contour') {
            $level = $event->audience->contourLevel;
            $scope = in_array($level, $floor['contour_levels'], true) ? 'contour:'.$level : 'unknown';
        }
        $result = $this->bridge->ingest(new BridgeEventEnvelope($event->eventId, $event->eventType, $meta->id, $event->occurredAt, $scope));

        return match ($result) {
            BridgeIngestResult::Delivered => $this->feed->publish($event),
            BridgeIngestResult::Skipped => DeliveryResult::confirmed(),
            BridgeIngestResult::Failed => DeliveryResult::quarantine(ProblemCode::EventIdentityConflict, 'bridge.conflict'),
        };
    }
}
