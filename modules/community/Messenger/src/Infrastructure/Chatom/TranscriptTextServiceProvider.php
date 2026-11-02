<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenToolsPlatform\Chatom\SdkCanonicalJson;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\ServiceProvider;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

/** Explicit owning host composition. The ordinary application never registers this provider automatically. */
final class TranscriptTextServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('messenger.chatom.enabled') !== true || config('messenger.chatom.text.enabled') !== true
            || ! $this->app->bound(TranscriptTextSettings::class)) {
            throw new CapabilityUnavailable('community.chatom.text', 'community', 'explicit_text_settings_required');
        }
        $this->app->register(TranscriptServiceProvider::class);
        $this->app->register(MessengerTranscriptServiceProvider::class);
        $this->app->bind(CanonicalJson::class, SdkCanonicalJson::class);
        $this->app->bind(AssistantDirectory::class, TranscriptAssistantDirectory::class);
        $this->app->bind(IncomingSelection::class, TranscriptIncomingSelection::class);
        $this->app->bind(IncomingInbox::class, TranscriptIncomingInbox::class);
        $this->app->bind(SourceInvalidator::class, TranscriptSourceInvalidator::class);
        $this->app->scoped(TranscriptResponseAuthority::class);
        $this->app->bind(OwnerDeliveryGate::class, fn () => $this->app->make(TranscriptResponseAuthority::class));
        $this->app->bind(ResponseAuthority::class, fn () => $this->app->make(TranscriptResponseAuthority::class));
        $providers = config('chatom.actors.providers', []);
        if (! is_array($providers)) {
            throw new CapabilityUnavailable('community.chatom.text', 'community', 'actor_providers_required');
        }
        if (! in_array(AssistantProvider::class, $providers, true)) {
            config(['chatom.actors.providers' => [...$providers, AssistantProvider::class]]);
        }
    }

    /** Explicit activation for an already bound private channel; the actual owner authorizes native membership. */
    public function enable(MessengerChannelRef $channel): void
    {
        $runtime = $this->app->make(TranscriptTextFactory::class)->channel($channel);
        $runtime->text->enable();
        $context = ($runtime->context)('chatom.intake');
        $binding = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->agentools_binding;
        if (! is_array($binding) || ! is_string($binding['assistant_ref'] ?? null)) {
            throw new CapabilityUnavailable('community.chatom.text', 'community', 'explicit_binding_required');
        }
        $this->app->make(Members::class)->add(new AddMember(channel: ChannelId::from($channel->ref),
            member: ActorRef::of('agentools', $binding['assistant_ref']), actor: ActorRef::of('account', $context->identity->actorRef->value),
            space: SpaceId::from('default')));
        ($runtime->context)('chatom.intake');
    }
}
