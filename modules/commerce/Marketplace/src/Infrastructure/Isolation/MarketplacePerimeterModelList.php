<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Isolation;

use Illuminate\Support\Facades\File;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktCommissionScheduleEntry;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPartnerAgreement;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;

/** Explicit isolation perimeter for marketplace invariant 97 / inv. 80 model-list (D101/D140). */
final class MarketplacePerimeterModelList
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<class-string> */
    public static function models(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        self::$cached = [
            MktAuthorProfile::class,
            MktListing::class,
            MktSubmission::class,
            MktPurchase::class,
            MktLiveSession::class,
            MktAuthorLedgerEntry::class,
            MktPartnerAgreement::class,
            MktCommissionScheduleEntry::class,
            MktRecordingDestruction::class,
        ];

        return self::$cached;
    }

    /**
     * Allow school_id exclusively inside the multi-school storefront portal table (mkt_school_portals);
     * every Inv-97 marketplace perimeter table and other migration must remain free of school_id.
     *
     * @return list<string> migration-relative paths that mention school_id outside mkt_school_portals
     */
    public static function migrationSchoolIdViolations(): array
    {
        $violations = [];
        foreach (File::allFiles(dirname(__DIR__, 3).'/database/migrations') as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source) || preg_match('/\bschool_id\b/', $source) !== 1) {
                continue;
            }
            // Strip only CREATE TABLE [commerce.]mkt_school_portals (...) blocks before scanning.
            $stripped = (string) preg_replace(
                '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:commerce\.)?mkt_school_portals\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)\s*;/is',
                '',
                $source,
            );
            if (preg_match('/\bschool_id\b/', $stripped) === 1) {
                $violations[] = $file->getRelativePathname();
            }
        }

        return $violations;
    }

    /** @return list<string> */
    public static function scanForViolations(string $source): array
    {
        $violations = [];
        foreach (self::models() as $model) {
            $short = class_basename($model);
            if (preg_match('/\b'.preg_quote($short, '/').'\b/', $source) === 1
                || str_contains($source, $model)) {
                $violations[] = $model;
            }
        }

        return $violations;
    }
}
