<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use Chatom\Messages\Contracts\MessagePurge;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Support\Facades\DB;
use LogicException;

readonly class TenantSpaceErasureDriver
{
    public function __construct(
        private TenantContext $tenant,
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
        private MessagePurge $messages,
    ) {}

    /** @return list<string> */
    public function listTenantSpaces(string $tenantId, string $scopeKind): array
    {
        $this->assertTenant($tenantId);
        $spaces = array_map(static fn (Space $space): string => $space->getId(), $this->spaces->all());

        return $scopeKind === 'all_spaces' ? $spaces : array_values(array_intersect($spaces, [$scopeKind]));
    }

    /** @return array{messages_purged: int, tombstones_written: int, held_messages: int} */
    public function purgeSubjectInSpace(string $tenantId, string $spaceId, string $subjectUserId, string $authorizationId): array
    {
        $this->assertTenant($tenantId);
        $space = SpaceId::from($spaceId);
        $connection = $this->transactions->connection($space);
        if ($connection !== DB::connection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Subject erasure requires the Messenger receipt transaction.');
        }

        $definition = $this->spaces->get($space);
        $messages = $connection->table($definition->table('messages'));
        $purged = $held = 0;
        foreach ((clone $messages)->where('sender_type', 'account')->where('sender_id', $subjectUserId)->lazyById(100, 'id') as $row) {
            try {
                $this->messages->purge(new PurgeMessage(MessageId::from($row->id), $space));
            } catch (MessageRejectedException $e) {
                if ($e->reason() !== RejectionCode::PurgeBlocked) {
                    throw $e;
                }
                $held++;

                continue;
            }

            if ((clone $messages)->where('id', $row->id)->exists()) {
                throw new LogicException('Chatom did not remove the message.');
            }

            // Keep one content-free native receipt even for a send without a client idempotency key.
            $connection->table($definition->table('receipts'))->insert([
                'actor_type' => 'system',
                'actor_id' => 'edufy.subject-erasure',
                'operation' => 'edufy.subject-erasure',
                'target_key' => $row->id,
                'client_key' => $authorizationId,
                'fingerprint_version' => 1,
                'fingerprint' => hash('sha256', $spaceId.':'.$row->id.':'.$authorizationId),
                'state' => 'committed',
                'outcome' => 'created',
                'resource_type' => 'message',
                'resource_id' => $row->id,
                'retention' => 'resource_purged',
                'attempt' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $purged++;
        }

        $connection->table($definition->table('message_hides'))
            ->where('actor_type', 'account')->where('actor_id', $subjectUserId)->delete();

        return ['messages_purged' => $purged, 'tombstones_written' => $purged, 'held_messages' => $held];
    }

    private function assertTenant(string $tenantId): void
    {
        if ($tenantId !== 'platform:installation' || $this->tenant->current()?->value !== $tenantId) {
            throw new LogicException('Subject erasure requires the active installation context.');
        }
    }
}
