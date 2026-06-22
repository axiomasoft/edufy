<?php

declare(strict_types=1);

namespace App\Dto\Actions\Session;

/**
 * Команда старта ИИ-сессии: ученик, для которого стартуем, и предмет. subject резолвится в
 * discipline_id (NOT NULL у урока и ai-сессии) — см. SubjectDisciplineResolver. В MVP
 * единственный допустимый предмет — математика.
 */
final readonly class StartSessionCommand
{
    public function __construct(
        public string $studentId,
        public string $subject,
    ) {}
}
