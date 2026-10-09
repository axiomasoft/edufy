<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolver;
use Illuminate\Database\Eloquent\Model;

final readonly class AiVlmSessionSubjectResolver implements PersonalDataSubjectResolver
{
    public function key(): string
    {
        return 'ai_vlm_session';
    }

    /** @return list<string> */
    public function subjectUserIds(Model $model): array
    {
        if (! $model instanceof AiVlmResult) {
            return [];
        }

        OwnerAdmission::require('ai.infrastructure.lifecycle.aivlmsessionsubjectresolver.subjectUserIds');
        $studentId = AiSession::query()
            ->whereKey($model->ai_session_id)
            ->value('student_id');

        return is_string($studentId) && $studentId !== '' ? [$studentId] : [];
    }
}
