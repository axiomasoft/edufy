<?php

declare(strict_types=1);

namespace Social\Infrastructure\Lifecycle;

use Social\Domain\Models\PostMeta;

final readonly class PostMetaRetentionPolicy extends AbstractSocialRetentionPolicy
{
    protected function modelClass(): string
    {
        return PostMeta::class;
    }

    protected function clearColumns(): array
    {
        return ['about_student_id', 'depicted_student_ids', 'ai_task_id'];
    }
}
