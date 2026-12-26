<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Tests\Feature\BilliumCommerceScenario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Billium\BilliumMarketplaceMoneyAdapter;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tests\TestCase;

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/BilliumCutoverProductionBindingTest.php';

final class MarketplaceBilliumCutoverTest extends TestCase
{
    use BilliumCommerceScenario;

    public function test_listing_payment_witnesses_one_author_credit_and_the_applied_billium_charge(): void
    {
        $this->startFinancialSession('seller:edufy_platform');
        $actor = $this->canonicalActor();
        $buyer = $this->canonicalActor();
        $student = $this->canonicalActor();
        $author = MktAuthorProfile::factory()->create(['user_id' => $actor]);
        $listing = MktListing::factory()->create(['author_profile_id' => $author->id]);
        $payment = (string) Str::uuid();
        $intent = 'payout-'.Str::uuid();
        DB::connection('commerce')->table('commerce.bil_payments')->insert([
            'id' => $payment,
            'customer_type' => 'parent',
            'customer_id' => $buyer,
            'provider' => 'yookassa',
            'external_id' => 'yk-'.$payment,
            'amount' => '100.00',
            'currency' => 'RUB',
            'status' => 'succeeded',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $purchase = MktPurchase::factory()->create(['listing_id' => $listing->id, 'buyer_id' => $buyer, 'student_id' => $student,
            'amount' => '100.00', 'commission_amount' => '15.00', 'author_amount' => '85.00', 'payment_id' => $payment,
            'status' => 'paid', 'paid_at' => now()]);
        $account = 'acct:parent:'.$buyer;
        $evidence = $this->recordSettledCharge($account, $intent, $payment, 10000);
        $port = app(MarketplaceMoneyCutoverPort::class);
        self::assertInstanceOf(BilliumMarketplaceMoneyAdapter::class, $port);
        $qualify = fn (int $net) => app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:cutover'), fn () => $port->qualifyPurchaseAndAuthorPayoutCutover($purchase->id, $author->id,
            $payment, $intent, 10000, 1500, $net, 'RUB', 'confirmed_settled'));
        $first = $qualify(8500);
        self::assertFalse($first->settlementHold);
        self::assertFalse($first->replayed);
        self::assertSame($evidence, $first->witnessKind);
        self::assertSame($first->grossMinor, $first->commissionMinor + $first->netMinor);
        self::assertTrue($qualify(8500)->replayed);
        $sale = DB::table('commerce.mkt_author_ledger')->where(['purchase_id' => $purchase->id, 'author_profile_id' => $author->id])->sole();
        self::assertSame('sale_income', $sale->entry_type);
        self::assertSame('85.00', $sale->delta);
        $charge = DB::table('commerce.bil_payment_reconcile_projections')->where(['operation_ref' => $payment, 'billing_account_ref' => $account])->sole();
        self::assertSame(10000, (int) $charge->captured_minor);
        self::assertSame('RUB', $charge->currency);
        $this->expectExceptionMessage('split_conservation');
        $qualify(8499);
    }
}
