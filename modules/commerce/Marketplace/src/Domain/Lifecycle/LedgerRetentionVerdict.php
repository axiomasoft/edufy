<?php

declare(strict_types=1);

namespace Marketplace\Domain\Lifecycle;

use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPartnerAgreement;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final class LedgerRetentionVerdict
{
    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->registerErasure(
            contour: 'mkt_author_ledger',
            handler: MktLedgerRetainErasureHandler::class,
            models: [MktAuthorLedgerEntry::class],
            retentionBasis: MktLedgerRetainErasureHandler::BASIS,
        );

        $registry->registerErasure(
            contour: 'mkt_partner_agreements',
            handler: MktPartnerRetainErasureHandler::class,
            models: [MktPartnerAgreement::class],
            retentionBasis: MktPartnerRetainErasureHandler::BASIS,
        );

        $registry->registerErasure(
            contour: 'mkt_listings',
            handler: MktListingRetainErasureHandler::class,
            models: [MktListing::class],
            retentionBasis: MktListingRetainErasureHandler::BASIS,
        );

        $registry->registerErasure(
            contour: 'mkt_submissions',
            handler: MktSubmissionRetainErasureHandler::class,
            models: [MktSubmission::class],
            retentionBasis: MktSubmissionRetainErasureHandler::BASIS,
        );
    }
}

final readonly class MktLedgerRetainErasureHandler implements ErasureHandler
{
    public const BASIS = 'P0.13/OQ-22: норма и срок хранения авторских проводок не названы. Строки append-only (инв. 99) не удаляются; это не юридический срок хранения.';

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: self::BASIS);
    }
}

final readonly class MktPartnerRetainErasureHandler implements ErasureHandler
{
    public const BASIS = 'P0.13: договорные доказательства с автором; retain до юридического вердикта.';

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: self::BASIS);
    }
}

final readonly class MktListingRetainErasureHandler implements ErasureHandler
{
    public const BASIS = 'Каталожные метаданные листинга без person-level фактов ребёнка; operational revoke — отдельный course.revoke_access.';

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: self::BASIS);
    }
}

final readonly class MktSubmissionRetainErasureHandler implements ErasureHandler
{
    public const BASIS = 'Премодерационная заявка — процессный артефакт автора, не субъектные данные ученика.';

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: self::BASIS);
    }
}
