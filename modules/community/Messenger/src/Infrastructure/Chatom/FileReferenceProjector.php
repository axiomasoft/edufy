<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Contracts\MessengerChannelRef;
use Throwable;

final readonly class FileReferenceProjector implements ExtensionHandlerV2, ProvidesViewerProjection
{
    public function __construct(private MessageSnapshotReader $messages, private ChatomHostAccess $host,
        private FileReferenceVisibility $files, private ViewerMessageReader $visibility, private ChannelAccess $access) {}

    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        throw new NodePayloadException('file_reference_is_not_executable');
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        return new NodeActionProjection([], [], null);
    }

    public function projectForViewer(string $viewerId, array $instances): array
    {
        $result = $wanted = [];
        foreach ($instances as $instance) {
            $result[$instance['messageId']][$instance['instanceId']] = ['redacted' => true];

            if ($instance['space'] === 'default' && $instance['actorType'] === 'account') {
                $wanted[$instance['messageId']][$instance['instanceId']] = true;
            }
        }
        $space = SpaceId::from('default');
        foreach (array_chunk(array_keys($wanted), 200) as $ids) {
            $candidates = $refs = $channels = [];

            try {
                $rows = $this->messages->findMany(space: $space, ids: array_map(MessageId::from(...), $ids));
                $actor = ActorRef::of(type: 'account', id: $viewerId);
                $references = array_map(static fn ($row): MessageReferenceId => new MessageReferenceId($row->channel, $row->id), $rows);
                $visible = $this->visibility->visibilityOf(space: $space, viewer: $actor, references: $references);
                foreach ($rows as $row) {
                    if ($row->status->isHiddenFromStream() || ($visible[$row->id->value] ?? null) !== MessageReadVisibility::Visible) {
                        continue;
                    }

                    if (! array_key_exists($row->channel->value, $channels)) {
                        try {
                            $this->host->viewer(new MessengerChannelRef($row->channel->value), $viewerId);
                            $channels[$row->channel->value] = true;
                        } catch (Throwable) {
                            $channels[$row->channel->value] = false;
                        }
                    }

                    if (! $channels[$row->channel->value]) {
                        continue;
                    }
                    foreach ($row->content->extensionNodes() as $attrs) {
                        $instance = $attrs['instanceId'] ?? null;

                        if (($attrs['ext'] ?? null) !== FileReferenceCodec::SLUG || ! is_string($instance)
                            || ! isset($wanted[$row->id->value][$instance])) {
                            continue;
                        }

                        try {
                            $file = FileReferenceCodec::payload($attrs)->fileId;
                            $refs[$file] = true;
                            $candidates[] = [$row->id->value, $instance, $file, $row->revision];
                        } catch (NodePayloadException) {
                            continue;
                        }
                    }
                }
                $grants = $this->files->visible(accountId: $viewerId, fileIds: array_keys($refs));
                $visible = $this->visibility->visibilityOf(space: $space, viewer: $actor, references: $references);
                $current = [];
                $channelVisible = [];
                foreach ($this->messages->findMany(space: $space, ids: array_map(MessageId::from(...), $ids)) as $row) {
                    if ($row->status->isHiddenFromStream()) {
                        continue;
                    }
                    $channelKey = $row->channel->value;

                    if (! array_key_exists($channelKey, $channelVisible)) {
                        $channelVisible[$channelKey] = $this->access->view(space: $space, channel: $row->channel, actor: $actor);
                    }

                    if ($channelVisible[$channelKey]) {
                        $current[$row->id->value] = $row->revision;
                    }
                }
                foreach ($candidates as [$message, $instance, $file, $revision]) {
                    if (($grants[$file] ?? false) === true && ($visible[$message] ?? null) === MessageReadVisibility::Visible
                        && ($current[$message] ?? null) === $revision) {
                        $result[$message][$instance] = ['file_id' => $file];
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $result;
    }
}
