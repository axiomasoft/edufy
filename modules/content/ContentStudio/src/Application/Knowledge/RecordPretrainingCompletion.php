<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class RecordPretrainingCompletion
{
    public function execute(string $studentId, string $topicId, ?string $videoRef = null): KbPretrainingCompletion
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.recordpretrainingcompletion.execute', 'content');

        return DB::transaction(function () use ($studentId, $topicId, $videoRef): KbPretrainingCompletion {
            /** @var KbPretrainingCompletion|null $existing */
            $existing = KbPretrainingCompletion::query()
                ->where('student_id', $studentId)
                ->where('topic_id', $topicId)
                ->lockForUpdate()
                ->first();

            $completedAt = now();

            if ($existing !== null) {
                $existing->forceFill([
                    'completed_at' => $completedAt,
                    'video_ref' => $videoRef ?? $existing->video_ref,
                ])->save();

                return $existing->refresh();
            }

            return KbPretrainingCompletion::query()->create([
                'student_id' => $studentId,
                'topic_id' => $topicId,
                'video_ref' => $videoRef,
                'completed_at' => $completedAt,
            ]);
        });
    }
}
