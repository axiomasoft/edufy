<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Str;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Throwable;

/** Consumes current Files grants. Other typed owners require their own published display authority. */
final readonly class TranscriptOwnerVisibility implements OwnerVisibility
{
    public function __construct(private FileReferenceVisibility $files) {}

    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $result = $files = [];
        foreach ($sources as $source) {
            $result[$source->key()] = false;

            if ($source->owner === 'files' && Str::isUuid($source->id)) {
                $files[$source->id] = $source;
            }
        }

        if (config('messenger.chatom.enabled') !== true || $space->value !== 'default'
            || $viewer->type !== 'account' || ! Str::isUuid($viewer->id) || $files === []) {
            return $result;
        }

        try {
            $grants = $this->files->visible(accountId: $viewer->id, fileIds: array_keys($files));
            foreach ($files as $id => $file) {
                $result[$file->key()] = ($grants[$id] ?? false) === true;
            }
        } catch (Throwable) {
            return $result;
        }

        return $result;
    }
}
