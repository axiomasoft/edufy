<?php

declare(strict_types=1);

namespace Social\Infrastructure\Realtime;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\ChannelNamer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Social\Infrastructure\SocKit\SocKitWireBoundary;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Contracts\OutboxConsumer;
use SocKit\Operations\Data\DeliveryResult;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Enums\ReplayMode;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

final readonly class SocKitReverbFeedPublisher implements OutboxConsumer
{
    public function __construct(private TenantContext $tenant, private ChannelNamer $channels, private BroadcastManager $broadcasts) {}

    public function consume(EventEnvelope $event, ReplayMode $mode): DeliveryResult
    {
        if ($event->eventType !== 'posts.published' || $mode === ReplayMode::ProjectionOnly) {
            return DeliveryResult::confirmed();
        }

        // SocKit delivers the durable envelope only after commit and after its own current boundary checks.
        SocKitWireBoundary::outsideTransaction();
        $ref = $event->payload['post'] ?? null;
        $school = $event->surface->host->value;
        if (! $ref instanceof ResourceRef || $ref->kind !== ResourceKind::Post || ! $ref->panel->equals($event->panel)
            || $event->panel->value !== 'edufy.social' || $event->surface->host->type !== 'school'
            || $event->sourceInstallation->id !== $school || ! Str::isUuid($school)) {
            return DeliveryResult::quarantine(ProblemCode::PayloadInvalid, 'reverb.invalid_post');
        }

        return $this->tenant->runFor(new TenantKey('school', $school), function () use ($school, $ref, $event): DeliveryResult {
            $author = DB::connection('community')->table('soc_posts')->where([
                'panel' => $event->panel->value, 'installation' => $school, 'host_type' => 'school', 'host_key' => $school,
                'surface_kind' => $event->surface->kind->value, 'surface_incarnation' => $event->surface->incarnation->value,
                'id' => $ref->id, 'publication_state' => 'published', 'visibility' => 'visible', 'content_state' => 'retained',
                'revision' => $event->sourceRevision->value, 'privacy_revision' => $event->privacyRevision->value,
            ])->value('author_ref');
            if (! is_string($author) || ! str_starts_with($author, 'account:') || ! Str::isUuid(substr($author, 8))) {
                return DeliveryResult::confirmed();
            }

            // A publication can have a narrower audience than the school. The author's private channel carries only an invalidation.
            $channel = 'private-'.$this->channels->user(ActorRef::of('account', substr($author, 8)));
            $this->broadcasts->connection('reverb')->broadcast([$channel], 'posts.published', ['event_id' => $event->eventId]);

            return DeliveryResult::confirmed();
        });
    }
}
