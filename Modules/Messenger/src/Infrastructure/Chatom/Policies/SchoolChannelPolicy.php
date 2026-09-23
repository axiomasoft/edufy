<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Policies;

use Chatom\Contracts\Chatable;
use Chatom\Models\Channels\Channel;
use Chatom\Policies\Channels\ChannelPolicy;

readonly class SchoolChannelPolicy extends ChannelPolicy
{
    public function view(Chatable $actor, Channel $channel): bool
    {
        if ($this->parentAuditView(actor: $actor, channel: $channel)) {
            return true;
        }

        return parent::view(actor: $actor, channel: $channel);
    }

    public function addMember(Chatable $actor, Channel $channel): bool
    {
        unset($actor, $channel);

        return false;
    }

    /**
     * Stub for parent-audit visibility (сц. 12): резолюция по ChannelMeta и parent_link — P10 follow-up.
     */
    private function parentAuditView(Chatable $actor, Channel $channel): bool
    {
        unset($actor, $channel);

        return false;
    }
}
