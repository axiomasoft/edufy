<?php

declare(strict_types=1);

namespace Messenger\Application\ChatTranscript;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Ai\TranscriptAuthority;
use Messenger\Application\Ports\Transcript\AuthenticatedChannelAccess;
use Messenger\Application\Ports\Transcript\ChannelAuthorization;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

/** Explicit headless host opt-in. It creates no PLAN2 session, turn, inbox or delivery state. */
final readonly class BindTranscript
{
    public function __construct(private AuthenticatedChannelAccess $access, private TranscriptAuthority $authority,
        private ChannelAuthorization $channels) {}

    /** @return array<string, mixed> */
    public function execute(MessengerChannelRef $channel): array
    {
        $accountId = $this->access->accountId();
        $this->access->channel($channel);
        $credential = request()->header('X-Actor-Credential');
        $facts = $this->authority->current(channel: $channel->ref, account: $accountId, purpose: 'bind',
            credential: is_string($credential) ? $credential : null);

        return DB::transaction(function () use ($channel, $accountId, $facts): array {
            $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->lockForUpdate()->firstOrFail();
            $this->channels->local($channel->ref, $accountId, $facts['assistant_ref'], 'bind');
            $binding = $meta->agentools_binding;

            if (is_array($binding)) {
                foreach (['version', 'tenant', 'channel_ref', 'subject_ref', 'assistant_ref', 'session_ref'] as $key) {
                    if (($binding[$key] ?? null) !== $facts[$key]) {
                        throw new AuthorizationException('MESSENGER_TRANSCRIPT_BINDING_CONFLICT');
                    }
                }
            }
            $meta->forceFill(['agentools_binding' => $facts])->save();

            return $facts;
        });
    }
}
