<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Application\Ports\Ai\SessionKnowledgePort;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class SessionKnowledgeAdapter implements SessionKnowledgePort
{
    public function __construct(private KbResolverPort|false|null $resolver = null) {}

    public function forTopic(string $topicId, ?string $schoolId, ?string $classId): array
    {
        $resolution = OwnerAdmission::resolve($this->resolver, KbResolverPort::class)->resolve(
            topicId: $topicId,
            context: new KbContext(scopeIds: array_filter([
                'school' => $schoolId,
                'class' => $classId,
            ], is_string(...))),
        );
        $content = [];
        $trace = [];
        foreach ($resolution->entries as $entry) {
            $content[] = json_encode($entry->content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $trace[] = [
                'entry_id' => $entry->entryId,
                'scope' => $entry->matchedScope,
                'mode' => $entry->mode,
                'order' => $entry->applicationOrder,
            ];
        }

        return ['text' => implode("\n", $content), 'trace' => $trace];
    }
}
