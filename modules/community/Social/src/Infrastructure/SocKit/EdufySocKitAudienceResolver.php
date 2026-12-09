<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\AudienceEvaluator;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Contracts\AudienceResolver;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AudienceSubject;
use SocKit\Audience\Data\AudienceVerdict;
use SocKit\Audience\Data\PrivacyFloor;
use SocKit\Operations\Data\EventEnvelope;

final readonly class EdufySocKitAudienceResolver implements AudienceResolver
{
    public function __construct(private AudienceEvaluator $evaluator) {}

    public function decideRead(ActorContext $viewer, AudienceSubject $subject): AudienceVerdict
    {
        // PostStore and PostFeed use the UUID for a batch item and posts.current for a scalar read.
        // Their stored audience is independent of the self-addressed guard used to open a surface.
        if (Str::isUuid($subject->key) || in_array($subject->key, ['posts.current', 'groups.content_boundary'], true)) {
            $key = EdufySurfaceKindMap::privacyFloorKey($subject->surface->kind);
            $floor = $key === null ? null : config('social.floors.'.$key);
            if (! is_array($floor) || ! in_array($subject->spec->scope?->value, $floor['allowed_scopes'], true)) {
                return AudienceVerdict::deny('audience.denied.scope_not_allowed');
            }
        }
        if (in_array($viewer->kind, [ActorKind::Service, ActorKind::System], true)) {
            if ($viewer->provenance !== ContextProvenance::Worker || $subject->surfaceArchived || ! Str::isUuid($subject->key)
                || ! $viewer->installation->equals($subject->installation)
                || ! app(ActionAuthorizer::class)->decide(new ActionRequest($viewer, 'sockit.events.deliver', $subject->surface))->isAllowed()) {
                return AudienceVerdict::deny('audience.denied.outside_surface');
            }
            $wire = DB::connection('community')->table('soc_outbox')->where([
                'installation' => $subject->installation->id, 'panel' => $subject->surface->panel->value,
                'kind' => $subject->surface->kind->value, 'host_type' => $subject->surface->host->type,
                'host_key' => $subject->surface->host->value, 'incarnation' => $subject->surface->incarnation->value,
                'event_id' => $subject->key, 'source_generation' => config('sockit.events.source_generation'),
            ])->value('envelope');
            $event = is_string($wire) ? EventEnvelope::fromWire(json_decode($wire, true, flags: JSON_THROW_ON_ERROR)) : null;

            return $event !== null && $event->eventId === $subject->key && $event->sourceInstallation->equals($subject->installation)
                && $event->surface->equals($subject->surface) && $event->audience->toWire() === $subject->spec->toWire()
                ? AudienceVerdict::allow('audience.allowed.contour_live') : AudienceVerdict::deny('audience.denied.outside_surface');
        }

        return $this->evaluator->decideRead($viewer, $subject);
    }

    public function decidePublish(ActorContext $author, AudienceSubject $subject, PrivacyFloor $floor): AudienceVerdict
    {
        return $this->evaluator->decidePublish($author, $subject, $floor);
    }
}
