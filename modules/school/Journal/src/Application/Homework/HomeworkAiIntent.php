<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Illuminate\Support\Str;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;

/** One durable request per submission attempt; callers hold the submission row lock. */
final class HomeworkAiIntent
{
    /** @return array<string, mixed> */
    public static function remember(Submission $submission, Assignment $assignment, string $actorId): array
    {
        if ($submission->ai_check_intent !== null) {
            return $submission->ai_check_intent;
        }

        $intent = [
            'operation_id' => (string) Str::uuid7(),
            'state' => 'prepared',
            'request' => [
                'agentCode' => 'homework_check',
                'schoolId' => $submission->school_id,
                'input' => [
                    'assignment_description' => $assignment->description,
                    'content_text' => $submission->content_text,
                    'answers' => $submission->answers,
                ],
                'subjectType' => 'jrn_submissions',
                'subjectId' => $submission->id,
                'studentId' => $submission->student_id,
                'initiatedBy' => $actorId,
            ],
            'handle' => null,
        ];
        $submission->forceFill(['ai_check_intent' => $intent])->save();

        // JSONB normalizes object key order. Send the stored form on the first delivery as well as every replay.
        return $submission->refresh()->ai_check_intent;
    }
}
