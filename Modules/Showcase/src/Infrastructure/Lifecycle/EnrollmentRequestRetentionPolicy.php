<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class EnrollmentRequestRetentionPolicy implements RetentionPolicy
{
    public function __construct(private TombstoneRetentionRunner $runner) {}

    public function model(): string
    {
        return EnrollmentRequest::class;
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
            modelClass: EnrollmentRequest::class,
            settingKey: $this->settingKey(),
            clearColumns: ['parent_name', 'phone', 'email', 'comment', 'student_user_id'],
            at: $at,
        );
    }
}
