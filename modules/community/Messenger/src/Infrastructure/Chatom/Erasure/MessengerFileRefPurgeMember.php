<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;

final readonly class MessengerFileRefPurgeMember implements MessagePurgeMemberV2
{
    public function __construct(private SpaceDefinitions $spaces, private SpaceTransactions $transactions) {}

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        $connection = $this->transactions->connection($space);
        $definition = $this->spaces->get($space);
        $held = $connection->table($definition->table('messages'))->where('id', $message->value)
            ->whereIn('status', ['pending', 'hidden'])->exists();

        return $held || ($space->value === 'forum' && $connection->table($definition->table('flags'))
            ->where('message_id', $message->value)->whereNull('resolved_at')->exists());
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $connection = $this->transactions->connection($space);
        $definition = $this->spaces->get($space);
        $connection->table($definition->table('message_hides'))->where('message_id', $message->id->value)->delete();

        // edufy.file-ref is embedded in the message document. Chatom scrubs captured
        // copies and force-deletes the document. Messenger never deletes the file itself.
    }
}
