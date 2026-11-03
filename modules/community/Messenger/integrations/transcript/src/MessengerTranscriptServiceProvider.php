<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\ServiceProvider;
use Messenger\Application\Ports\Ai\ArtifactReferenceVisibility;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Infrastructure\Clients\Ai\HttpArtifactReferenceVisibility;

/** Explicit optional host binding; never auto-discovered or a PLAN2 runtime composition. */
final class MessengerTranscriptServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('messenger.chatom.enabled') !== true || ! interface_exists(OwnerVisibility::class)) {
            throw new CapabilityUnavailable('community.chatom.transcript_refs', 'community', 'transcript_composition_required');
        }
        $this->app->bind(ArtifactReferenceVisibility::class, HttpArtifactReferenceVisibility::class);
        $this->app->bind(TranscriptMemberAccess::class, TranscriptMemberAuthorization::class);
        $this->app->bind(OwnerVisibility::class, TranscriptOwnerVisibility::class);
    }
}
