<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Domain\Tax\RussianTaxCalculator;
use Billing\Domain\Tax\StatutoryRetentionCalculator;
use Billing\Domain\Tax\TaxComputationInput;
use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyCreditAccountAuthority;
use Billing\Infrastructure\BilliumRust\FiscalPolicyResolver;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\ProviderHttpEgress;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\BilliumRust\SellerTaxInputResolver;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use DateTimeImmutable;
use DomainException;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class RussianTaxAndRetentionCalculatorTest extends TestCase
{
    private const string SELLER = 'seller:edufy_platform';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-01T00:00:00Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dated_vat_and_statutory_grounds(): void
    {
        $calc = new RussianTaxCalculator;
        $cases = [
            ['2025-12-31', 'osno', 'standard', 'general_service', null, null, 2000],
            ['2026-01-01', 'osno', 'standard', 'general_service', null, null, 2200],
            ['2026-01-01', 'osno', 'standard', 'reduced_vat_goods', null, null, 1000],
            ['2026-01-01', 'osno', 'standard', 'zero_rated_export', null, null, 0],
            ['2026-01-01', 'usn_6', 'usn_vat_5', 'general_service', null, null, 500],
            ['2026-01-01', 'usn_15', 'usn_vat_7', 'general_service', null, null, 700],
            ['2026-01-01', 'usn_15', 'standard', 'general_service', null, null, 2200],
            ['2026-01-01', 'usn_6', 'exempt', 'general_service', 'nk_rf_art_145_usn_threshold', null, 0],
            ['2026-01-01', 'npd', 'exempt', 'general_service', 'npd', null, 0],
            ['2026-01-01', 'individual_none', 'exempt', 'general_service', 'individual_none', null, 0],
            ['2026-01-01', 'vat_exempt_edu_149', 'standard', 'educational_licensed', 'nk_rf_art_149_edu_license', 'Л-001', 0],
            ['2026-01-01', 'vat_exempt_edu_149', 'standard', 'licensed_education', 'nk_rf_art_149_edu_license', null, 2200],
            ['2026-01-01', 'vat_exempt_edu_149', 'standard', 'digital_credits', 'nk_rf_art_149_edu_license', 'Л-001', 2200],
        ];
        foreach ($cases as [$day, $regime, $status, $category, $ground, $license, $expected]) {
            $rule = $calc->resolveRule(new TaxComputationInput(
                self::SELLER, new DateTimeImmutable($day.'T00:00:00Z'), $category, $regime, $status, $ground, $license,
            ));
            self::assertSame($expected, $rule->rateBps);
            self::assertSame($category, $rule->evidence()['operation_category']);
            self::assertSame($expected === 0 ? $ground : null, $rule->evidence()['exemption_ground']);
        }
    }

    public function test_vat_changes_at_the_utc_year_boundary(): void
    {
        $calculator = new RussianTaxCalculator;
        foreach ([
            '2026-01-01T00:00:00Z' => 2200,
            '2025-12-31T21:00:00-03:00' => 2200,
            '2026-01-01T02:59:59+03:00' => 2000,
        ] as $point => $rate) {
            $rule = $calculator->resolveRule(new TaxComputationInput(
                self::SELLER, new DateTimeImmutable($point), 'general_service', 'osno',
            ));
            self::assertSame($rate, $rule->rateBps, $point);
        }
    }

    public function test_seller_tax_input_resolver_maps_frozen_profiles_and_license_dates(): void
    {
        $point = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $licensed = SellerTaxInputResolver::sellerInput(self::SELLER, $point, 'licensed_education', [
            'taxRegime' => 'vat_exempt_edu_149',
            'verifiedEducationLicense' => 'Л-001',
            'eduLicenseIssuedAt' => '2025-12-01',
        ]);
        self::assertSame('Л-001', $licensed->verifiedEducationLicense);
        self::assertSame('nk_rf_art_149_edu_license', $licensed->exemptionGround);

        $futureLicense = SellerTaxInputResolver::sellerInput(self::SELLER, $point, 'licensed_education', [
            'taxRegime' => 'vat_exempt_edu_149',
            'verifiedEducationLicense' => 'Л-002',
            'eduLicenseIssuedAt' => '2026-02-01',
        ]);
        self::assertNull($futureLicense->verifiedEducationLicense);

        $usn = SellerTaxInputResolver::sellerInput(self::SELLER, $point, 'general_service', [
            'taxRegime' => 'usn_6',
            'exemptionGround' => 'usn_art_145_exempt',
        ]);
        self::assertSame('exempt', $usn->payerVatStatus);
        self::assertSame('nk_rf_art_145_usn_threshold', $usn->exemptionGround);
    }

    public function test_fiscal_policy_resolver_builds_ffd_receipt_and_rejects_mismatched_totals(): void
    {
        $resolver = new FiscalPolicyResolver;
        self::assertSame('none', $resolver->select('b2g', 'bank_transfer'));
        self::assertSame('psp_passthrough', $resolver->select('b2c', 'bank_card', 'yookassa'));
        self::assertSame('fiscal_driver', $resolver->select('b2c', 'sbp', 'atol'));

        $receipt = $resolver->receipt([
            'totalMinor' => 12200,
            'buyerSnapshot' => ['email' => 'buyer@example.test'],
            'linesSnapshot' => [
                ['lineRef' => 'l1', 'componentRef' => 'ai.credits.basic', 'description' => 'AI Credits', 'quantity' => '1'],
            ],
            'taxSnapshot' => [
                'lines' => [
                    ['lineRef' => 'l1', 'grossMinor' => 12200, 'taxCode' => 'RU_VAT_22'],
                ],
            ],
        ]);
        self::assertSame('buyer@example.test', $receipt['customer']['email']);
        self::assertSame(11, $receipt['items'][0]['vat_code']);
        self::assertSame('122.00', $receipt['items'][0]['amount']['value']);

        $this->expectException(DomainException::class);
        $resolver->receipt([
            'totalMinor' => 9999,
            'buyerSnapshot' => ['email' => 'buyer@example.test'],
            'linesSnapshot' => [
                ['lineRef' => 'l1', 'componentRef' => 'ai.credits.basic', 'quantity' => '1'],
            ],
            'taxSnapshot' => [
                'lines' => [
                    ['lineRef' => 'l1', 'grossMinor' => 12200, 'taxCode' => 'RU_VAT_22'],
                ],
            ],
        ]);
    }

    public function test_retention_clamps_years_and_includes_the_last_fractional_second(): void
    {
        $calc = new StatutoryRetentionCalculator;
        $issueDate = new DateTimeImmutable('2026-01-15T00:00:00Z');
        foreach (['invoice', 'act', 'upd', 'credit_note', 'correction'] as $type) {
            $end = $calc->until($type, (int) $issueDate->format('Y'), 3);
            self::assertSame('accounting_primary', $calc->category($type));
            self::assertSame('2032-01-01T00:00:00+00:00', $end->format(DATE_ATOM));
            self::assertGreaterThan(new DateTimeImmutable('2031-12-31T23:59:59.999999Z'), $end);
        }

        $archive = new DateTimeImmutable('2034-01-01T00:00:00Z');
        $hold = new DateTimeImmutable('2035-01-01T00:00:00Z');
        $pin = new DateTimeImmutable('2036-01-01T00:00:00Z');
        self::assertSame($archive, $calc->until('act', 2026, 5, $archive));
        self::assertSame($hold, $calc->until('act', 2026, 5, $archive, $hold));
        self::assertSame($pin, $calc->until('act', 2026, 5, $archive, $hold, $pin));
    }

    public function test_commerce_container_resolves_rust_billium_bindings_without_legacy_rls_groups(): void
    {
        $harness = new class('test_commerce_container_resolves_rust_billium_bindings_without_legacy_rls_groups') extends ServiceTestCase {};
        try {
            $app = $harness->createApplication();
            $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", SODIUM_CRYPTO_SIGN_SEEDBYTES));
            $app['config']->set('billium_rust', [
                'client_kid' => 'edufy-client-test',
                'client_seed' => sodium_bin2hex(str_repeat("\x22", SODIUM_CRYPTO_SIGN_SEEDBYTES)),
                'server_kid' => 'billium-server-test',
                'server_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($serverPair)),
            ]);
            self::assertInstanceOf(BilliumRustPaymentFacade::class, $app->make(BillingPaymentPort::class));
            self::assertInstanceOf(BilliumQualifiedMoneyAdapter::class, $app->make(BilliumCutoverQualificationPort::class));
            self::assertInstanceOf(EdufyCreditAccountAuthority::class, $app->make(CreditAccountAuthorityPort::class));
            self::assertInstanceOf(HostAuthorityCredentials::class, $app->make(HostAuthorityCredentials::class));
            self::assertInstanceOf(ProviderHttpEgress::class, $app->make(ProviderHttpEgress::class));
            self::assertInstanceOf(AtolFiscalClient::class, $app->make(AtolFiscalClient::class));
            self::assertInstanceOf(YooKassaClient::class, $app->make(YooKassaClient::class));
            self::assertInstanceOf(PullHostSpiWorker::class, $app->make(PullHostSpiWorker::class));
            self::assertNull($app['config']->get('edufy-billing-host.rls'));
        } finally {
            HandleExceptions::flushState($this);
        }
    }
}
