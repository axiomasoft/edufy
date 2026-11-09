<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use Chatom\Actors\Data\ActorRef;
use Illuminate\Auth\Access\AuthorizationException;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

/** An assistant is visible only inside its current explicitly bound private transcript. */
final readonly class TranscriptMemberAuthorization implements TranscriptMemberAccess
{
    public function allows(ChannelMeta $meta, MessengerChannelRef $channel, ActorRef $viewer, ActorRef $member): bool
    {
        $binding = $meta->agentools_binding;
        if (config('messenger.chatom.text.enabled') !== true || $member->type !== 'agentools'
            || ! is_array($binding) || ($binding['subject_ref'] ?? null) !== $viewer->id
            || ($binding['assistant_ref'] ?? null) !== $member->id || $meta->school_id === null) {
            return false;
        }
        $session = new SessionId(new TenantId('school-'.$meta->school_id),
            'edufy:chatom:channel:'.$channel->ref);
        try {
            app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel])->authorize($session, 'chatom.display');
        } catch (ContractViolation) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_UNAVAILABLE');
        }

        return true;
    }
}
