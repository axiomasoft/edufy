<?php

declare(strict_types=1);

use Billing\Domain\Models\Payment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

uses(RefreshDatabase::class);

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

    $grep = (int) shell_exec("grep -rc 'school_id' Modules/Marketplace/database/migrations/ 2>/dev/null | awk -F: '{s+=\$2} END {print s+0}'");

    expect($grep)->toBe(0);
});

it('keeps marketplace models outside BelongsToSchool global scope', function (): void {
    expect(array_key_exists(BelongsToSchoolScope::class, (new MktListing)->getGlobalScopes()))->toBeFalse();
});

it('rejects a second non-terminal submission for the same listing', function (): void {
    $listing = MktListing::factory()->create();
    MktSubmission::factory()->create([
        'listing_id' => $listing->id,
        'status' => MktSubmissionStatus::Submitted->value,
    ]);

    expect(fn () => MktSubmission::factory()->create([
        'listing_id' => $listing->id,
        'status' => MktSubmissionStatus::Prescreen->value,
    ]))->toThrow(QueryException::class);
});

it('rejects a second sale_income ledger row for the same purchase', function (): void {
    $purchase = MktPurchase::factory()->create();
    MktAuthorLedgerEntry::factory()->saleIncome(purchase: $purchase)->create();

    expect(fn () => MktAuthorLedgerEntry::factory()->saleIncome(purchase: $purchase)->create())
        ->toThrow(QueryException::class);
});

it('rejects a second purchase with the same payment_id', function (): void {
    $payment = Payment::factory()->manual()->create();
    $listing = MktListing::factory()->create();
    MktPurchase::factory()->create([
        'listing_id' => $listing->id,
        'payment_id' => $payment->id,
        'status' => MktPurchaseStatus::Paid->value,
    ]);

    expect(fn () => MktPurchase::factory()->create([
        'listing_id' => $listing->id,
        'payment_id' => $payment->id,
        'status' => MktPurchaseStatus::Paid->value,
    ]))->toThrow(QueryException::class);
});

it('rejects a second active purchase for the same listing and student', function (): void {
    $listing = MktListing::factory()->create();
    $purchase = MktPurchase::factory()->create([
        'listing_id' => $listing->id,
        'status' => MktPurchaseStatus::Pending->value,
    ]);

    expect(fn () => MktPurchase::factory()->create([
        'listing_id' => $listing->id,
        'student_id' => $purchase->student_id,
        'status' => MktPurchaseStatus::Paid->value,
    ]))->toThrow(QueryException::class);
});

it('rejects marketplace money rows with a non-platform currency', function (): void {
    $listing = MktListing::factory()->create();

    expect(fn () => DB::table('mkt_listings')->where('id', $listing->id)->update(['currency' => 'USD']))
        ->toThrow(QueryException::class);
});

it('links mkt_purchases.payment_id to bil_payments with a foreign key', function (): void {
    $foreignKeys = DB::table('information_schema.table_constraints as tc')
        ->join('information_schema.key_column_usage as kcu', function ($join): void {
            $join->on('tc.constraint_name', '=', 'kcu.constraint_name')
                ->on('tc.table_schema', '=', 'kcu.table_schema');
        })
        ->join('information_schema.constraint_column_usage as ccu', function ($join): void {
            $join->on('ccu.constraint_name', '=', 'tc.constraint_name')
                ->on('ccu.table_schema', '=', 'tc.table_schema');
        })
        ->where('tc.constraint_type', 'FOREIGN KEY')
        ->where('tc.table_name', 'mkt_purchases')
        ->where('kcu.column_name', 'payment_id')
        ->where('ccu.table_name', 'bil_payments')
        ->count();

    expect($foreignKeys)->toBe(1);
});
