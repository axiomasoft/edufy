<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\ServiceProvider;

/** Explicit optional host binding; never auto-discovered or a PLAN2 runtime composition. */
final class MessengerTranscriptServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('messenger.chatom.enabled') !== true || ! interface_exists(OwnerVisibility::class)) {
            throw new CapabilityUnavailable('community.chatom.transcript_refs', 'community', 'transcript_composition_required');
        }
        $this->app->bind(OwnerVisibility::class, TranscriptOwnerVisibility::class);
    }
}
