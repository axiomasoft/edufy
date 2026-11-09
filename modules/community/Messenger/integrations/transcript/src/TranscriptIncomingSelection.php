<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\IncomingTarget;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Domain\Models\ChannelMeta;

/** Commit-time local routing only. Current remote authority is rechecked by the real intake consumer. */
final readonly class TranscriptIncomingSelection implements IncomingSelection
{
    public function __construct(private TenantContext $tenant) {}

    public function targets(SpaceId $origin, MessageSnapshot $message): array
    {
        $scope = $this->tenant->key();
        if (config('messenger.chatom.text.enabled') !== true || $origin->value !== 'default'
            || $scope->type !== 'school' || $scope->id === null || $message->sender->type !== 'account') {
            return [];
        }
        $binding = ChannelMeta::query()->where('chatom_channel_ref', $message->channel->value)->first()?->agentools_binding;
        if (! is_array($binding) || ($binding['tenant'] ?? null) !== 'school:'.$scope->id
            || ($binding['subject_ref'] ?? null) !== $message->sender->id
            || ! is_string($binding['assistant_ref'] ?? null) || ! is_string($binding['policy_revision'] ?? null)) {
            return [];
        }

        return [new IncomingTarget($binding['assistant_ref'], $binding['policy_revision'])];
    }
}
