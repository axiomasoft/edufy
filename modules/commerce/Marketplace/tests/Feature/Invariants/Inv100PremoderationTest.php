<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Infrastructure\Detectors\MarketplaceInvariantDetectors;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/../market-helpers.php';

uses()->group('MarketplaceInvariants');

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        marketEnsureAdultThreshold();
    });
});

describe('MarketplaceInvariants inv 100', function (): void {
    it('detector finds zero published listings without approved latest submission', function (): void {
        publishedMarketListing();

        expect(MarketplaceInvariantDetectors::publishedWithoutApprovedSubmission())->toBe([])
            ->and(MarketplaceInvariantDetectors::listingsWithMultipleOpenSubmissions())->toBe([]);
    });

    it('negative ritual: a second open submission is rejected by the active-listing unique index', function (): void {
        [$author, , , $listing] = publishedMarketListing();
        $now = now('UTC');

        DB::table('mkt_submissions')->insert([
            'id' => (string) Str::uuid7(),
            'listing_id' => $listing->id,
            'submitted_by' => $author->id,
            'status' => MktSubmissionStatus::Submitted->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        expect(function () use ($listing, $author, $now): void {
            DB::transaction(function () use ($listing, $author, $now): void {
                DB::table('mkt_submissions')->insert([
                    'id' => (string) Str::uuid7(),
                    'listing_id' => $listing->id,
                    'submitted_by' => $author->id,
                    'status' => MktSubmissionStatus::InReview->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        })->toThrow(QueryException::class);

        expect(MarketplaceInvariantDetectors::listingsWithMultipleOpenSubmissions())->toBe([]);
    });
});
