<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Erasure;

use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Platform\Infrastructure\Lifecycle\ErasureSchoolQuery;

final readonly class ModerationErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry|false|null $registry = null) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.infrastructure.erasure.moderationerasurehandler.erase');
        $counts = ['anonymized' => 0, 'retained' => 0];

        \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Platform\Contracts\DataLifecycleRegistry::class)->forEachContext(operation: function () use ($subjectUserId, &$counts): void {
            $counts['anonymized'] += ErasureSchoolQuery::scoped(Report::class)
                ->where('reporter_id', $subjectUserId)
                ->update(['reporter_id' => null, 'comment' => null]);
            $counts['anonymized'] += ErasureSchoolQuery::scoped(Sanction::class)
                ->where('user_id', $subjectUserId)
                ->update(['reason' => '[erased]']);
            $counts['retained'] += Appeal::query()
                ->where('submitted_by', $subjectUserId)
                ->count();
        });

        return new ErasureReport(
            action: 'anonymize',
            counts: $counts,
            retentionBasis: $counts['retained'] > 0
                ? 'DP-08 §2.2: апелляции удерживаются как юридически значимая история модерации.'
                : null,
        );
    }
}
