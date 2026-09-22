<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Context;

use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Domain\Sessions\Models\AiSession;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;

final readonly class BuildSessionContext
{
    public function __construct(
        private KbResolverPort $kb,
        private SocraticPromptContract $socratic,
    ) {}

    /** @return array{prompt: string, kb_trace: list<array{entry_id: string, scope: string, mode: string, order: int}>} */
    public function build(AiSession $session): array
    {
        $injection = $this->inject(session: $session);
        $parts = [
            'Ты — интерактивный тьютор Edufy.',
            'Методическая база (детерминированная kb-инъекция, не similarity/RAG):',
            $injection->text === '' ? '[методические записи отсутствуют]' : $injection->text,
            'Текущий материал из lib_-RAG: [контур отсутствует; не подменять методической KB].',
        ];

        return [
            'prompt' => $this->socratic->apply(prompt: implode("\n\n", $parts)),
            'kb_trace' => $injection->trace,
        ];
    }

    private function inject(AiSession $session): KbInjection
    {
        if ($session->kb_topic_id === null) {
            return new KbInjection(text: '', trace: []);
        }

        $resolution = $this->kb->resolve(
            topicId: $session->kb_topic_id,
            context: new KbContext(scopeIds: array_filter([
                'school' => $session->school_id,
                'class' => $session->class_id,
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

        return new KbInjection(text: implode("\n", $content), trace: $trace);
    }
}
