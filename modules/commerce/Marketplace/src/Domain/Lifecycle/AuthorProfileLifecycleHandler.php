<?php

declare(strict_types=1);

namespace Marketplace\Domain\Lifecycle;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Marketplace\Application\Ports\Platform\RetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;

final class AuthorProfileLifecycleHandler
{
    public const RETENTION_BASIS = 'P0.13 pending: author marketplace profile retention until legal verdict; mechanism active with default 0 days.';

    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->register(model: MktAuthorProfile::class, policy: AuthorProfileRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'mkt_author_profiles',
            handler: AuthorProfileErasureHandler::class,
            models: [MktAuthorProfile::class],
            retentionBasis: self::RETENTION_BASIS,
        );
    }
}

final readonly class AuthorProfileRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays|false|null $retention = null) {}

    public function model(): string
    {
        return MktAuthorProfile::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.mkt_author_profile_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.lifecycle.authorprofileretentionpolicy.purge');
        $days = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \Marketplace\Application\Ports\Platform\RetentionDays::class)->days(key: $this->settingKey());
        if ($days <= 0) {
            return new RetentionResult;
        }

        return $this->purgeRows(
            modelClass: MktAuthorProfile::class,
            days: $days,
            at: $at,
            timestampColumn: 'updated_at',
        );
    }
}

final readonly class AuthorProfileErasureHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.lifecycle.authorprofileerasurehandler.erase');
        $count = MktAuthorProfile::query()
            ->where('user_id', $subjectUserId)
            ->update([
                'display_name' => 'erased',
                'bio' => null,
                'payout_details' => null,
                'verification' => null,
            ]);

        return new ErasureReport(action: 'anonymize', counts: ['profiles_anonymized' => $count]);
    }
}
