<?php

declare(strict_types=1);

namespace Marketplace\Domain\Lifecycle;

use Carbon\CarbonImmutable;
use Marketplace\Application\Ports\Identity\ErasureTombstones;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

final class PurchaseLifecycleHandler
{
    public const RETENTION_BASIS = 'P0.13 pending: marketplace purchase facts; financial ledger rows retained separately (inv. 99).';

    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->register(model: MktPurchase::class, policy: PurchaseRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'mkt_purchases',
            handler: PurchaseErasureHandler::class,
            models: [MktPurchase::class],
            retentionBasis: self::RETENTION_BASIS,
        );
    }
}

final readonly class PurchaseRetentionPolicy implements RetentionPolicy
{
    public function model(): string
    {
        return MktPurchase::class;
    }

    public function mechanism(): string
    {
        return 'retain';
    }

    public function settingKey(): string
    {
        return '';
    }

    public function guards(): array
    {
        return [PurchaseLifecycleHandler::RETENTION_BASIS];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return new RetentionResult;
    }
}

final readonly class PurchaseErasureHandler implements ErasureHandler
{
    public function __construct(private ErasureTombstones|false|null $users = null) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.lifecycle.purchaseerasurehandler.erase');
        $asStudent = MktPurchase::query()->where('student_id', $subjectUserId)->count();
        $asBuyer = MktPurchase::query()->where('buyer_id', $subjectUserId)->count();
        if ($asStudent === 0 && $asBuyer === 0) {
            return new ErasureReport(action: 'anonymize', counts: [
                'purchases_student_anonymized' => 0,
                'purchases_buyer_anonymized' => 0,
            ]);
        }

        $tombstoneId = $this->tombstoneId(subjectUserId: $subjectUserId);
        $this->ensureTombstone(tombstoneId: $tombstoneId);

        $students = MktPurchase::query()
            ->where('student_id', $subjectUserId)
            ->update(['student_id' => $tombstoneId]);
        $buyers = MktPurchase::query()
            ->where('buyer_id', $subjectUserId)
            ->update(['buyer_id' => $tombstoneId]);

        return new ErasureReport(
            action: 'anonymize',
            counts: [
                'purchases_student_anonymized' => $students,
                'purchases_buyer_anonymized' => $buyers,
            ],
        );
    }

    private function tombstoneId(string $subjectUserId): string
    {
        $hash = md5('mkt-purchase-erasure:'.$subjectUserId);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3)
            .'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }

    private function ensureTombstone(string $tombstoneId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.lifecycle.purchaseerasurehandler.ensureTombstone');
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->users, ErasureTombstones::class)->ensureErasureTombstone($tombstoneId);
    }
}
