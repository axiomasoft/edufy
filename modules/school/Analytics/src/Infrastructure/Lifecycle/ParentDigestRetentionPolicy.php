<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Lifecycle;

use Analytics\Domain\Models\ParentDigest;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;

final readonly class ParentDigestRetentionPolicy implements RetentionPolicy
{
    public function __construct(private TombstoneRetentionRunner $runner) {}

    public function model(): string
    {
        return ParentDigest::class;
    }

    public function mechanism(): string
    {
        return 'tombstone';
    }

    public function settingKey(): string
    {
        return 'privacy.soc_retention_days';
    }

    public function guards(): array
    {
        return ['active_complaint', 'active_sanction', 'legal_hold', 'journal_attachment'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return $this->runner->purge(
            modelClass: ParentDigest::class,
            settingKey: $this->settingKey(),
            clearColumns: [
                'last_mark_at',
                'unread_summaries_count',
                'open_disputes_count',
                'pending_homework_count',
                'latest_summary_id',
                'latest_recommendation_id',
            ],
            at: $at,
        );
    }
}
