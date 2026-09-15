<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;

final readonly class UnavailableAiCheckPort implements AiCheckPort
{
    public function request(string $submissionId, string $actorId): never
    {
        throw new JournalException('AI-проверка будет доступна после подключения контура AiCore.');
    }
}
