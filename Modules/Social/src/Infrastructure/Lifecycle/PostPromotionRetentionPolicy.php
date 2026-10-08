<?php

declare(strict_types=1);

namespace Social\Infrastructure\Lifecycle;

use Social\Domain\Models\PostPromotion;

final readonly class PostPromotionRetentionPolicy extends AbstractSocialRetentionPolicy
{
    protected function modelClass(): string
    {
        return PostPromotion::class;
    }

    protected function clearColumns(): array
    {
        return ['body', 'about_student_id', 'depicted_student_ids', 'author_user_id', 'confirmed_by'];
    }
}
