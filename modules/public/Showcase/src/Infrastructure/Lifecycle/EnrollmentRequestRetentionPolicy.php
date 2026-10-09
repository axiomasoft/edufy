<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Lifecycle;

use App\Runtime\CompositionManifest;
use Carbon\CarbonImmutable;
use Closure;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class EnrollmentRequestRetentionPolicy implements RetentionPolicy
{
    private Closure $runnerResolver;

    public function __construct(?Closure $runnerResolver = null)
    {
        $this->runnerResolver = $runnerResolver ?? static fn () => app()->make(TombstoneRetentionRunner::class);
    }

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
        app(CompositionManifest::class)->requireCapability('public.showcase.retention_execution');

        return ($this->runnerResolver)()->purge(
            modelClass: EnrollmentRequest::class,
            settingKey: $this->settingKey(),
            clearColumns: ['parent_name', 'phone', 'email', 'comment', 'student_user_id'],
            at: $at,
        );
    }
}
