<?php

declare(strict_types=1);

namespace AiCore\Application\Lessons;

use AiCore\Contracts\MaterialPassageReader;
use AiCore\Domain\Lessons\LessonIntent;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Headless Edufy preparation using an explicitly actor-bound current Content reader. No execution. */
final readonly class PrepareLesson
{
    public function __construct(private MaterialPassageReader $passages) {}

    public function execute(LessonIntent $intent, string $learnerId, string $classId, string $topicId,
        string $entryId, int $sectionIndex, int $requestedRevision): PreparedLesson
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Lesson preparation requires owner observations outside a database transaction.');
        }

        return new PreparedLesson($intent, $this->passages->read($learnerId, $classId, $topicId,
            $entryId, $sectionIndex, $requestedRevision));
    }
}
