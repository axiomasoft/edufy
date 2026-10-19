<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Dictation;

use Illuminate\Validation\ValidationException;
use Journal\Application\Ports\Ai\DictatedBehaviorNotePort;
use Journal\Domain\Enums\BehaviorNoteKind;
use Journal\Domain\Models\BehaviorNote;
use LogicException;

final readonly class DictatedBehaviorNoteWriter implements DictatedBehaviorNotePort
{
    public function insert(
        string $schoolId,
        string $studentId,
        string $authorId,
        string $kind,
        string $text,
        string $aiTaskId,
    ): string {
        if (BehaviorNoteKind::tryFrom($kind) === null || trim($text) === '') {
            throw ValidationException::withMessages([
                'kind' => ['Для заметки о поведении нужны допустимый kind и текст.'],
            ]);
        }

        $note = BehaviorNote::query()->create([
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'author_id' => $authorId,
            'kind' => $kind,
            'text' => $text,
            'is_visible_to_parent' => true,
            'ai_task_id' => $aiTaskId,
        ]);

        $id = $note->id;
        if ($id === '') {
            throw new LogicException('Идентификатор заметки о поведении пуст.');
        }

        return $id;
    }
}
