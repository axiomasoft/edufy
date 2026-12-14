<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\ChannelEventCursor;
use AgenTools\Chatom\Bridge\ChatomHistorySource;
use AgenTools\Chatom\Bridge\TextResponsePublisher;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptProjector;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenTools\Ports\HistorySource;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Packman\Plugins\Laravel\ExtensionRegistrar;

final class EdufyChatomBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Load just the Messenger owner adapters from the optional transcript library.
        $host = dirname(__DIR__, 3).'/integrations/transcript/src/';
        foreach (['SchoolTranscriptTenantMapping', 'TranscriptOwnerVisibility', 'TranscriptAssistantDirectory',
            'TranscriptIncomingSelection', 'TranscriptMemberAuthorization', 'TranscriptHostAuthorization',
            'MessengerTranscriptServiceProvider'] as $adapter) {
            require_once $host.$adapter.'.php';
        }

        config(['messenger.chatom.text.enabled' => true]);
        ExtensionRegistrar::builtInFor($this->app, TranscriptPlugin::class);
        // Supplies the space-backed AgentRouteGuard (maxBotHops = 0), schema and guarded delivery.
        $this->app->register(TranscriptServiceProvider::class);
        $this->app->register(MessengerTranscriptServiceProvider::class);
        config(['chatom.actors.providers' => array_values(array_unique([
            ...config('chatom.actors.providers', []), AssistantProvider::class,
        ]))]);

        $this->app->bind(AssistantDirectory::class, TranscriptAssistantDirectory::class);
        $this->app->bind(TenantMapping::class, SchoolTranscriptTenantMapping::class);
        $this->app->bind(IncomingSelection::class, TranscriptIncomingSelection::class);
        $this->app->extend(IncomingSelection::class, fn (IncomingSelection $selection): SchoolOutboxSelection => new SchoolOutboxSelection(
            $selection,
            $this->app->make(TenantMapping::class),
            $this->app->make(BridgeScope::class),
            $this->app->make(SpaceTransactions::class),
            $this->app->make(SpaceDefinitions::class),
        ));
        $this->app->bind(VisibilityPolicy::class, SchoolTranscriptVisibility::class);
        $this->app->bind(TextResponsePublisher::class);

        $this->app->bind(ChatomHistorySource::class, function (): ChatomHistorySource {
            $mapping = $this->app->make(TenantMapping::class);
            $tenant = $mapping->parseCanonical($this->app->make(BridgeScope::class)->tenant() ?? '');

            return new ChatomHistorySource(
                SpaceId::from('default'),
                $this->app->make(ChatomHostAccess::class)->actor(),
                $this->app->make(ViewerMessageReader::class),
                $this->app->make(MessageSnapshotReader::class),
                $this->app->make(ChannelAccess::class),
                $this->app->make(VisibilityPolicy::class),
                $mapping,
                $tenant,
            );
        });
        $this->app->alias(ChatomHistorySource::class, HistorySource::class);

        $this->app->bind(ChannelEventCursor::class, function (): ChannelEventCursor {
            $space = SpaceId::from('default');
            $connection = $this->app->make(SpaceTransactions::class)->connection($space);
            $table = $this->app->make(SpaceDefinitions::class)->get($space)->table(AgentRoutesSchema::CHANNEL_EVENTS_TABLE);

            return ChannelEventCursor::fromPdo($connection->getPdo(), $this->app->make(VisibilityPolicy::class),
                $connection->getTablePrefix().$table);
        });
    }
}

/** Select only explicitly bound assistants, inside the native message transaction. */
final readonly class SchoolOutboxSelection implements IncomingSelection
{
    public function __construct(
        private IncomingSelection $selection,
        private TenantMapping $mapping,
        private BridgeScope $scope,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
    ) {}

    public function targets(SpaceId $origin, MessageSnapshot $message): array
    {
        $tenant = $this->scope->tenant() ?? '';
        if ($this->mapping->parseCanonical($tenant) !== $tenant) {
            throw new InvalidTenantScopeException;
        }

        $targets = $this->selection->targets($origin, $message);
        if ($targets === []) {
            return [];
        }

        // A concurrent/existing capture assignment must win. IncomingConsumer checks the winner.
        $table = $this->spaces->get($this->scope->canonical($origin))->table(AgentRoutesSchema::ROUTES_TABLE);
        foreach ($targets as $target) {
            $this->transactions->connection($origin)->table($table)->insertOrIgnore([
                'bot_id' => $target->assistant,
                'channel_id' => $message->channel->value,
                'route' => AgentRouteGuard::ROUTE_OUTBOX,
            ]);
        }

        return $targets;
    }
}

/** TranscriptProjector uses TranscriptOwnerVisibility for the current external source grants. */
final readonly class SchoolTranscriptVisibility implements VisibilityPolicy
{
    public function __construct(
        private ChannelAccess $channels,
        private ViewerMessageReader $reader,
        private MessageSnapshotReader $snapshots,
        private TranscriptProjector $projector,
        private TenantMapping $mapping,
        private BridgeScope $scope,
    ) {}

    public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool
    {
        if (! $this->canView($space, $channel, $viewer)) {
            return false;
        }
        $visibility = $this->reader->visibilityOf($space, $viewer, [new MessageReferenceId($channel, $messageId)]);
        if (($visibility[$messageId->value] ?? null) !== MessageReadVisibility::Visible) {
            return false;
        }

        $message = $this->snapshots->find($space, $messageId);
        if ($message === null || $message->channel->value !== $channel->value || $message->status->isHiddenFromStream()) {
            return false;
        }
        $instances = [];
        foreach ($message->content->extensionNodes() as $node) {
            $slug = $node['ext'] ?? null;
            if (! is_string($slug) || ! str_starts_with($slug, 'agentools.')) {
                continue;
            }
            if (! isset(TranscriptPlugin::CODECS[$slug]) || ! is_string($node['instanceId'] ?? null)) {
                return false;
            }
            $instances[] = ['space' => $space->value, 'actorType' => $viewer->type,
                'messageId' => $messageId->value, 'instanceId' => $node['instanceId']];
        }
        if ($instances === []) {
            return true;
        }

        $projection = $this->projector->projectForViewer($viewer->id, $instances);
        foreach ($instances as $instance) {
            $grant = $projection[$messageId->value][$instance['instanceId']] ?? null;
            if ($grant === null || ($grant['redacted'] ?? false)) {
                return false;
            }
        }

        return true;
    }

    public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool
    {
        if ($kind === ChannelEventCursor::KIND_TURN_STATUS) {
            [$turn, $status] = array_pad(explode(':', $payloadRef, 2), 2, '');

            return Str::isUuid($turn) && in_array($status, ChannelEventCursor::ALLOWED_TURN_STATUSES, true)
                && $this->canView($space, $channel, $viewer);
        }

        // Only IDs of already published messages or tombstones may leave the channel log.
        if (! Str::isUuid($payloadRef)) {
            return false;
        }

        return match ($kind) {
            ChannelEventCursor::KIND_MESSAGE_CREATED => $this->isMessageVisible($space, $channel, $viewer, MessageId::from($payloadRef)),
            ChannelEventCursor::KIND_MESSAGE_HIDDEN => $this->canView($space, $channel, $viewer),
            default => false,
        };
    }

    private function canView(SpaceId $space, ChannelId $channel, ActorRef $viewer): bool
    {
        if ($space->value !== 'default' || $viewer->type !== 'account' || ! Str::isUuid($viewer->id)) {
            return false;
        }

        $tenant = $this->scope->tenant();
        try {
            if ($tenant === null || $this->mapping->parseCanonical($tenant) !== $tenant) {
                return false;
            }
        } catch (InvalidTenantScopeException) {
            return false;
        }

        return $this->channels->view($space, $channel, $viewer);
    }
}
