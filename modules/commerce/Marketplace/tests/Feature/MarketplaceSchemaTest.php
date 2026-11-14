<?php

declare(strict_types=1);

use Billing\Domain\Models\Payment;
use Edufy\Kernel\Tenancy\BelongsToTenantScope;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Infrastructure\Detectors\MarketplaceInvariantDetectors;

beforeEach(function (): void {
    $this->artisan('migrate:fresh')->assertSuccessful();
    OwnerRuntimeFixture::connect();
});

afterEach(function (): void {
    OwnerRuntimeFixture::restore();
});

/** IDs are created by the separate Identity app under identity_runtime, before this Commerce app boots. */
function marketplaceSchemaAccounts(): array
{
    return json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
}

function marketplaceSchemaListing(): MktListing
{
    $author = MktAuthorProfile::factory()->create(['user_id' => marketplaceSchemaAccounts()[0]]);

    return MktListing::factory()->create(['author_profile_id' => $author->id]);
}

function marketplaceSchemaPurchase(array $attributes = []): MktPurchase
{
    $accounts = marketplaceSchemaAccounts();

    $attributes['listing_id'] ??= marketplaceSchemaListing()->id;

    return MktPurchase::factory()->create($attributes + [
        'buyer_id' => $accounts[1],
        'student_id' => $accounts[2],
    ]);
}

it('creates the six marketplace tables without school_id in migrations', function (): void {
    foreach ([
        'mkt_author_profiles',
        'mkt_listings',
        'mkt_submissions',
        'mkt_purchases',
        'mkt_live_sessions',
        'mkt_author_ledger',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $grep = (int) shell_exec("grep -rc 'school_id' modules/commerce/Marketplace/database/migrations/ 2>/dev/null | awk -F: '{s+=\$2} END {print s+0}'");

    expect($grep)->toBe(0);
});

it('keeps marketplace models outside BelongsToTenant global scope', function (): void {
    expect(array_key_exists(BelongsToTenantScope::class, (new MktListing)->getGlobalScopes()))->toBeFalse();
});

it('rejects a second non-terminal submission for the same listing', function (): void {
    $listing = marketplaceSchemaListing();
    MktSubmission::factory()->create([
        'listing_id' => $listing->id,
        'submitted_by' => marketplaceSchemaAccounts()[0],
        'status' => MktSubmissionStatus::Submitted->value,
    ]);

    expect(fn () => MktSubmission::factory()->create([
        'listing_id' => $listing->id,
        'submitted_by' => marketplaceSchemaAccounts()[0],
        'status' => MktSubmissionStatus::Prescreen->value,
    ]))->toThrow(QueryException::class);
});

it('keeps published violation ids in pluck order across 500-listing batches', function (): void {
    $author = MktAuthorProfile::factory()->create(['user_id' => marketplaceSchemaAccounts()[0]]);
    $listings = MktListing::factory()->count(501)->create([
        'author_profile_id' => $author->id, 'status' => MktListingStatus::Published->value,
    ]);
    foreach ([0 => [MktSubmissionStatus::Approved, MktSubmissionStatus::Rejected],
        1 => [MktSubmissionStatus::Rejected, MktSubmissionStatus::Approved],
        2 => [MktSubmissionStatus::Rejected, MktSubmissionStatus::Approved]] as $index => $statuses) {
        foreach ($statuses as $time => $status) {
            MktSubmission::factory()->create(['listing_id' => $listings[$index]->id,
                'submitted_by' => marketplaceSchemaAccounts()[0], 'status' => $status->value,
                'created_at' => now()->subMinutes(2 - $time)]);
        }
    }
    $expected = DB::table('mkt_listings')->where('status', 'published')->pluck('id')
        ->reject(fn (string $id): bool => in_array($id, [$listings[1]->id, $listings[2]->id], true))->values()->all();
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        if (str_contains($query->sql, 'from "mkt_submissions"')) {
            $reads++;
        }
    });
    $actual = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => MarketplaceInvariantDetectors::publishedWithoutApprovedSubmission());
    expect($actual)->toBe($expected)->and($reads)->toBe(2);
});

it('rejects a second sale_income ledger row for the same purchase', function (): void {
    $purchase = marketplaceSchemaPurchase();
    MktAuthorLedgerEntry::factory()->saleIncome(purchase: $purchase)->create();

    expect(fn () => MktAuthorLedgerEntry::factory()->saleIncome(purchase: $purchase)->create())
        ->toThrow(QueryException::class);
});

it('rejects a second purchase with the same payment_id', function (): void {
    $payment = Payment::factory()->manual()->create(['customer_id' => marketplaceSchemaAccounts()[1]]);
    $listing = marketplaceSchemaListing();
    marketplaceSchemaPurchase([
        'listing_id' => $listing->id,
        'payment_id' => $payment->id,
        'status' => MktPurchaseStatus::Paid->value,
    ]);

    expect(fn () => marketplaceSchemaPurchase([
        'listing_id' => $listing->id,
        'payment_id' => $payment->id,
        'status' => MktPurchaseStatus::Paid->value,
    ]))->toThrow(QueryException::class);
});

it('rejects a second active purchase for the same listing and student', function (): void {
    $listing = marketplaceSchemaListing();
    $purchase = marketplaceSchemaPurchase([
        'listing_id' => $listing->id,
        'status' => MktPurchaseStatus::Pending->value,
    ]);

    expect(fn () => marketplaceSchemaPurchase([
        'listing_id' => $listing->id,
        'student_id' => $purchase->student_id,
        'status' => MktPurchaseStatus::Paid->value,
    ]))->toThrow(QueryException::class);
});

it('rejects marketplace money rows with a non-platform currency', function (): void {
    $listing = marketplaceSchemaListing();

    expect(fn () => DB::table('mkt_listings')->where('id', $listing->id)->update(['currency' => 'USD']))
        ->toThrow(QueryException::class);
});

it('links mkt_purchases.payment_id to bil_payments with a foreign key', function (): void {
    // information_schema.constraint_column_usage hides constraints from a LOGIN that is not the table owner.
    // PostgreSQL's catalog still exposes the actual local FK to this unprivileged runtime.
    $foreignKeys = (int) DB::selectOne(
        'SELECT count(*) AS total FROM pg_constraint AS c
         JOIN pg_attribute AS a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
         WHERE c.contype = ? AND c.conrelid = to_regclass(?) AND c.confrelid = to_regclass(?) AND a.attname = ?',
        ['f', 'commerce.mkt_purchases', 'commerce.bil_payments', 'payment_id'],
    )->total;

    expect($foreignKeys)->toBe(1);
});

it('uses the commerce LOGIN and enforces real K1 without loading Identity ORM', function (): void {
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('commerce_runtime')
        ->and(class_exists('Identity\\Domain\\Models\\User'))->toBeFalse();
    try {
        MktAuthorProfile::factory()->create(['user_id' => '01920000-0000-7000-8000-0000000000ff']);
        $this->fail('K1 accepted an absent account.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0])->toBe('23503');
    }

})->group('k1-real');
