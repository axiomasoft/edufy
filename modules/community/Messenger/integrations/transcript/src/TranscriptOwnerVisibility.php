<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\RevisionedOwnerVisibility;
use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Str;
use Messenger\Application\Ports\Ai\ArtifactReferenceVisibility;
use Messenger\Application\Ports\Content\ContentReferenceVisibility;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Throwable;

/** Consumes current Files and published AiCore artifact display grants. */
final readonly class TranscriptOwnerVisibility implements RevisionedOwnerVisibility
{
    public function __construct(private FileReferenceVisibility $files, private ?ArtifactReferenceVisibility $artifacts = null,
        private ?ContentReferenceVisibility $content = null) {}

    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $result = $files = $artifacts = $knowledge = [];
        foreach ($sources as $source) {
            $result[$source->key()] = false;

            if ($source->owner === 'files' && Str::isUuid($source->id)) {
                $files[$source->id] = $source;
            } elseif ($source->owner === 'artifacts' && Str::isUuid($source->id)) {
                $artifacts[$source->id] = $source;
            } elseif ($source->owner === 'knowledge') {
                $knowledge[$source->id] = $source;
            }
        }

        if (config('messenger.chatom.enabled') !== true || $space->value !== 'default'
            || $viewer->type !== 'account' || ! Str::isUuid($viewer->id) || ($files === [] && $artifacts === [] && $knowledge === [])) {
            return $result;
        }

        try {
            $grants = $files === [] ? [] : $this->files->visible(accountId: $viewer->id, fileIds: array_keys($files));
            foreach ($files as $id => $file) {
                $result[$file->key()] = ($grants[$id] ?? false) === true;
            }

            if ($artifacts !== [] && $this->artifacts instanceof ArtifactReferenceVisibility) {
                $grants = $this->artifacts->visible(accountId: $viewer->id, artifactIds: array_keys($artifacts));
                foreach ($artifacts as $id => $artifact) {
                    $result[$artifact->key()] = ($grants[$id] ?? false) === true;
                }
            }

            if ($knowledge !== [] && $this->content instanceof ContentReferenceVisibility) {
                foreach (array_chunk($knowledge, 100, true) as $batch) {
                    $rows = $this->content->read($viewer->id, array_keys($batch));
                    foreach ($batch as $id => $ref) {
                        $result[$ref->key()] = ($rows[$id]['visible'] ?? false) === true;
                    }
                }
            }
        } catch (Throwable) {
            return $result;
        }

        return $result;
    }

    public function revisions(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $result = $knowledge = [];
        foreach ($sources as $source) {
            $result[$source->key()] = null;

            if ($source->owner === 'knowledge') {
                $knowledge[$source->id] = $source;
            }
        }

        if (config('messenger.chatom.enabled') !== true || $space->value !== 'default' || $viewer->type !== 'account'
            || ! Str::isUuid($viewer->id) || ! $this->content instanceof ContentReferenceVisibility) {
            return $result;
        }

        try {
            foreach (array_chunk($knowledge, 100, true) as $batch) {
                $rows = $this->content->read($viewer->id, array_keys($batch));
                foreach ($batch as $id => $ref) {
                    if (($rows[$id]['visible'] ?? false) === true) {
                        $result[$ref->key()] = $rows[$id]['revision'];
                    }
                }
            }
        } catch (Throwable) {
            return array_fill_keys(array_keys($result), null);
        }

        return $result;
    }
}
