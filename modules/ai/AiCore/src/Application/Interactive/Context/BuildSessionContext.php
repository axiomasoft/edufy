<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Context;

use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Domain\Sessions\Models\AiSession;

final readonly class BuildSessionContext
{
    public function __construct(
        private SessionKnowledgePort|false|null $knowledge = null,
        private SocraticPromptContract|false|null $socratic = null,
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
            'prompt' => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->socratic, \AiCore\Domain\Sessions\Guards\SocraticPromptContract::class)->apply(prompt: implode("\n\n", $parts)),
            'kb_trace' => $injection->trace,
        ];
    }

    private function inject(AiSession $session): KbInjection
    {
        if ($session->kb_topic_id === null) {
            return new KbInjection(text: '', trace: []);
        }

        $injection = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->knowledge, \AiCore\Contracts\SessionKnowledgePort::class)->forTopic(
            topicId: $session->kb_topic_id,
            schoolId: $session->school_id,
            classId: $session->class_id,
        );

        return new KbInjection(text: $injection['text'], trace: $injection['trace']);
    }
}
