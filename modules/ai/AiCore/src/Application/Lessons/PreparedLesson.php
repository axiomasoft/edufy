<?php

declare(strict_types=1);

namespace AiCore\Application\Lessons;

use AiCore\Contracts\MaterialPassageRead;
use AiCore\Domain\Lessons\LessonIntent;

/** Read-time domain projection, not a runtime receipt or a reusable disclosure grant. */
final readonly class PreparedLesson
{
    public function __construct(public LessonIntent $intent, public MaterialPassageRead $material) {}
}
