<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\Shape;
use AgenTools\Chatom\SourceAccess;
use AgenToolsPlatform\Chatom\NativeHistory;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Runtime\Connection;
use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Messenger\Contracts\MessengerChannelRef;
use PDO;

/** Current native projection after the caller's fresh host authorization. Only reference identities are indexed. */
final class TranscriptPayloadSources
{
    /** @var array<string,SourceReference> */
    private array $identities = [];

    public function __construct(private readonly Connection $db, private readonly NativeHistory $history,
        private readonly MessengerChannelRef $channel, private readonly SourceAccess $sources,
        private readonly MessageSnapshotReader $messages) {}

    /** Native delivery/derived repositories authorize the context immediately before this callback. */
    public function source(ExecutionContext $context, Ref $ref): void
    {
        $context->session->tenant->assertSame($ref->tenant);
        $this->visible($context, [$ref->value]);
    }

    /** PayloadPolicy is called before and after encrypted IO, with fresh current host authority each time. */
    public function payload(ExecutionContext $context, Ref $payload): void
    {
        $context->session->tenant->assertSame($payload->tenant);
        $statement = $this->db->execute('SELECT d.source_ref,d.source_revision,f.closed,f.watermark
            FROM '.$this->db->table('derived_payloads').' d JOIN '.$this->db->table('source_fences').' f
            ON f.tenant_id=d.tenant_id AND f.id=d.source_ref
            WHERE d.tenant_id=:tenant AND d.session_id=:session AND d.payload_id=:payload',
            ['tenant' => $payload->tenant->value, 'session' => $context->session->value, 'payload' => $payload->value]);
        $versions = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $row = Shape::record($row);
            $id = Connection::text($row, 'source_ref');
            $revision = Connection::number($row, 'source_revision');

            if ($row['closed'] !== false || Connection::number($row, 'watermark') !== $revision
                || (isset($versions[$id]) && $versions[$id] !== $revision)) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            $versions[$id] = $revision;
        }
        $refs = $this->visible($context, array_keys($versions));
        $current = [];
        foreach ($this->messages->findMany(SpaceId::from('default'), array_map(
            static fn (SourceReference $ref): MessageId => MessageId::from($ref->id), array_values($refs))) as $message) {
            $current[$message->id->value] = $message;
        }
        // No owner IO follows this last local revision check. A cached identity never supplies visibility or a version.
        foreach ($refs as $id => $ref) {
            $message = $current[$ref->id] ?? null;

            if ($message === null || $message->channel->value !== $this->channel->ref || $message->revision !== $versions[$id]) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string,SourceReference>
     */
    private function visible(ExecutionContext $context, array $ids): array
    {
        if ($ids === [] || count($ids) > 500) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }

        if (array_diff($ids, array_keys($this->identities)) !== []) {
            $manifest = $this->history->manifest($context, new Ref($context->session->tenant, $context->session->value), 9007199254740991);
            foreach ($manifest->messages as $message) {
                $ref = SourceReference::fromArray(['owner' => 'chatom',
                    'id' => substr($message->ref->value, strlen('chatom:message:')), 'channel_id' => $this->channel->ref]);
                $this->identities['chatom:source:'.BridgeKeys::hash(['space' => 'default', 'source' => $ref->toArray()])] = $ref;
            }
        }
        $refs = [];
        foreach ($ids as $id) {
            $refs[$id] = $this->identities[$id] ?? throw new ContractViolation(ErrorCode::StaleContext);
        }
        $grants = $this->sources->visible(SpaceId::from('default'), ActorRef::of('account', $context->identity->actorRef->value), array_values($refs));
        foreach ($refs as $ref) {
            if (($grants[$ref->key()] ?? false) !== true) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        }

        return $refs;
    }
}
