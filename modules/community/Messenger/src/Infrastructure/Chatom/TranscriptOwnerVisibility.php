<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Str;
use Messenger\Application\Ports\Ai\ArtifactReferenceVisibility;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Throwable;

/** Consumes current Files and published AiCore artifact display grants. */
final readonly class TranscriptOwnerVisibility implements OwnerVisibility
{
    public function __construct(private FileReferenceVisibility $files, private ?ArtifactReferenceVisibility $artifacts = null) {}

    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $result = $files = $artifacts = [];
        foreach ($sources as $source) {
            $result[$source->key()] = false;

            if ($source->owner === 'files' && Str::isUuid($source->id)) {
                $files[$source->id] = $source;
            } elseif ($source->owner === 'artifacts' && Str::isUuid($source->id)) {
                $artifacts[$source->id] = $source;
            }
        }

        if (config('messenger.chatom.enabled') !== true || $space->value !== 'default'
            || $viewer->type !== 'account' || ! Str::isUuid($viewer->id) || ($files === [] && $artifacts === [])) {
            return $result;
        }

        try {
            $grants = $files === [] ? [] : $this->files->visible(accountId: $viewer->id, fileIds: array_keys($files));
            foreach ($files as $id => $file) {
                $result[$file->key()] = ($grants[$id] ?? false) === true;
            }
            if ($artifacts !== [] && $this->artifacts !== null) {
                $grants = $this->artifacts->visible(accountId: $viewer->id, artifactIds: array_keys($artifacts));
                foreach ($artifacts as $id => $artifact) {
                    $result[$artifact->key()] = ($grants[$id] ?? false) === true;
                }
            }
        } catch (Throwable) {
            return $result;
        }

        return $result;
    }
}
