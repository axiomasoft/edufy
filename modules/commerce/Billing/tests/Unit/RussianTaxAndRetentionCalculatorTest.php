<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Domain\Enums\RussianAccountKind;
use Billing\Domain\Tax\RussianTaxCalculator;
use Billing\Domain\Tax\StatutoryRetentionCalculator;
use Billing\Domain\Tax\TaxComputationInput;
use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\Billium\Tax\EdufyDocumentTaxSnapshotAdapter;
use Billing\Infrastructure\Billium\Tax\EdufyRatingTaxSnapshotAdapter;
use Billing\Infrastructure\Billium\Tax\InvalidDocumentDraftConventionException;
use Billing\Infrastructure\Billium\Tax\OriginalTaxSnapshotRepository;
use Billing\Infrastructure\Billium\Tax\RatingComponentTaxCategoryRepository;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\Caller;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Data\DocumentLineBasis;
use Billium\Documents\Data\DocumentProfile;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\DocumentSeriesView;
use Billium\Documents\Data\RegisterDocumentProfile;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\TaxArithmeticLineInput;
use Billium\Documents\Data\TaxSnapshotRequest;
use Billium\Documents\Enums\DiscountTaxOrder;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\SeriesPeriodPolicy;
use Billium\Documents\Enums\TaxConvention;
use Billium\Documents\Internal\Tax\BcDocumentTaxArithmetic;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Rating\Data\Tax\TaxCorrectionRequest;
use Billium\Rating\Data\Tax\TaxResolutionRequest;
use Billium\Rating\Data\Tax\TaxSnapshot;
use Billium\Rating\Enums\TaxMode;
use Billium\Rating\Enums\TaxSnapshotKind;
use Billium\Rating\Internal\Canonical\CanonicalJson;
use DateTimeImmutable;
use DomainException;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

final class RussianTaxAndRetentionCalculatorTest extends TestCase
{
    private const string SELLER = 'seller:edufy_platform';

    private ?Container $previousContainer;

    private ?Container $previousFacade;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $container = new Container;
        $container->instance('config', new Repository(['billium' => ['connection' => 'commerce']]));
        $this->connection = $this->createStub(Connection::class);
        $this->connection->method('transactionLevel')->willReturn(0);
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($this->connection);
        $manager->method('getConnections')->willReturn([$this->connection]);
        $container->instance('db', $manager);
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Carbon::setTestNow('2026-09-01T00:00:00Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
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

    public function test_historical_document_matches_billium_arithmetic_after_year_boundary(): void
    {
        $arithmetic = new BcDocumentTaxArithmetic;
        $adapter = new EdufyDocumentTaxSnapshotAdapter(new RussianTaxCalculator, $arithmetic,
            new DocumentRenderBindingStore($this->createStub(CallerContext::class)));
        foreach ([TaxConvention::Exclusive, TaxConvention::Inclusive] as $convention) {
            foreach (DiscountTaxOrder::cases() as $order) {
                $request = $this->draft($convention, $order, DocumentType::CreditNote, true);
                $result = $adapter->resolve($request);
                $expected = $arithmetic->calculate([
                    new TaxArithmeticLineInput('education', '5.01', '0.01', '0.0000', 'RU_EXEMPT_EDU_ART_149_2_14'),
                    new TaxArithmeticLineInput('digital', '10.03', '0.03', '0.2000', 'RU_VAT_20'),
                ], $convention, 'RUB', 'half_even', $order);
                self::assertSame($convention, $result->convention);
                self::assertSame($expected->subtotalMinor, $result->subtotalMinor);
                self::assertSame($expected->taxMinor, $result->taxMinor);
                self::assertSame($expected->totalMinor, $result->totalMinor);
                self::assertSame('0.2000', $result->lines[1]->rateDecimal);
                self::assertSame('2025-12-31T20:00:00+00:00', $result->taxPoint);
                self::assertSame($result->evidenceDigest, $adapter->resolve($request)->evidenceDigest);
            }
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

    public function test_document_tax_uses_frozen_snake_case_reporting_period_end(): void
    {
        $finalization = $this->createStub(Builder::class);
        $finalization->method('where')->willReturnSelf();
        $finalization->method('first')->willReturn((object) [
            'terms_snapshot' => '{"reporting_period_end":"2025-12-31T23:59:59Z"}',
            'created_at' => '2026-01-01T00:01:00Z',
        ]);
        $store = $this->bindingStore(self::SELLER, ['billium_document_finalization' => $finalization]);
        $adapter = new EdufyDocumentTaxSnapshotAdapter(new RussianTaxCalculator, new BcDocumentTaxArithmetic, $store);

        $snapshot = $adapter->resolve($this->draft(TaxConvention::Exclusive, sellerSnapshot: ['taxRegime' => 'osno']));

        self::assertSame('2025-12-31T23:59:59+00:00', $snapshot->taxPoint);
        self::assertSame('0.2000', $snapshot->lines[0]->rateDecimal);
    }

    public function test_tutor_document_binds_canonical_school_account_and_explicit_scope(): void
    {
        $seller = 'seller:tutor:01950000-0000-7000-8000-000000000111';
        $account = '01950000-0000-7000-8000-000000000222';
        $school = '01950000-0000-7000-8000-000000000333';
        $requests = $this->createStub(Builder::class);
        $requests->method('where')->willReturnSelf();
        $requests->method('get')->willReturn(collect([(object) [
            'render_request_ref' => 'request', 'render_key_digest' => 'key', 'redacted_diagnostics' => '{}',
        ]]));
        $bindings = $this->createMock(Builder::class);
        $bindings->method('where')->willReturnSelf();
        $bindings->expects(self::once())->method('insertOrIgnore')->willReturnCallback(
            static function (array $binding) use ($seller, $account, $school): int {
                self::assertSame($seller, $binding['seller_ref']);
                self::assertSame('billing_account:'.$account, $binding['billing_account_ref']);
                self::assertSame('school', $binding['scope_type']);
                self::assertSame($school, $binding['scope_id']);

                return 1;
            },
        );
        $store = $this->bindingStore($seller, [
            'billium_document_render_request' => $requests,
            'bil_document_render_bindings' => $bindings,
        ]);
        $input = new RenderDocumentInput(
            $seller, 'test', 'document', 1, 'СЧ-2026-000001', DocumentType::Invoice, 'approved',
            'invoice', '1', 'template', 'ru', 'RUB', 10000, 2200, 12200, [], [], [],
            ['billingAccountRef' => 'acct:school:'.$account, 'scopeType' => 'school', 'scopeId' => $school], [], [],
        );

        $store->freeze($input, new DateTimeImmutable('2026-01-01T00:00:00Z'), 'output');
    }

    public function test_b2g_profile_accepts_treasury_seller_with_separate_eks_and_no_correspondent_account(): void
    {
        $seller = [
            'legalName' => 'Учебный центр', 'taxId' => '7707083893', 'legalAddress' => 'Москва',
            'accountKind' => RussianAccountKind::TreasuryAccount->value,
            'bankName' => 'Казначейство', 'bik' => '004525988', 'accountNumber' => '03100643000000018500',
            'eksAccountNumber' => '40102810545370000003',
        ];
        $registered = [];
        $profiles = $this->createMock(DocumentProfileRegistry::class);
        $profiles->expects(self::exactly(4))->method('register')->willReturnCallback(
            static function (RegisterDocumentProfile $profile) use (&$registered): DocumentProfile {
                $registered[$profile->profileRef] = $profile;

                return new DocumentProfile(
                    1, $profile->scope->sellerRef, $profile->scope->environment, $profile->profileRef, $profile->version,
                    $profile->jurisdictionRef, $profile->supportedTypes, $profile->numberingPolicy, $profile->taxSnapshotSchema,
                    $profile->correctionPolicy, $profile->requiredFields, $profile->retentionPolicyRef, $profile->sellerSnapshot,
                    true, 'digest',
                );
            },
        );
        $series = $this->createStub(DocumentSeriesRegistry::class);
        $series->method('createSeries')->willReturn(new DocumentSeriesView(
            1, self::SELLER, 'test', 'series', DocumentType::Invoice, '2026', SeriesPeriodPolicy::Yearly, 'Europe/Moscow',
            'СЧ', 6, 1, 1, true,
        ));

        (new BilliumDocumentProfilesSeeder)->register(
            $profiles, $series, new DocumentScope(self::SELLER, 'test'), $seller, 1, '2026',
        );

        $government = $registered['ru_b2g_ministry'];
        self::assertSame($seller, $government->sellerSnapshot);
        self::assertContains('seller.eksAccountNumber', $government->requiredFields);
        self::assertContains('buyer.eksAccountNumber', $government->requiredFields);
        foreach ($registered as $profile) {
            self::assertNotContains('seller.corrAccount', $profile->requiredFields);
        }
    }

    public function test_none_declared_keeps_convention_and_requires_a_statutory_exemption_on_every_line(): void
    {
        $adapter = new EdufyDocumentTaxSnapshotAdapter(new RussianTaxCalculator, new BcDocumentTaxArithmetic,
            new DocumentRenderBindingStore($this->createStub(CallerContext::class)));
        $exempt = $adapter->resolve($this->draft(TaxConvention::NoneDeclared));
        self::assertSame(TaxConvention::NoneDeclared, $exempt->convention);
        self::assertSame(0, $exempt->taxMinor);
        self::assertNotEmpty($exempt->noTaxReason);

        $this->expectException(InvalidDocumentDraftConventionException::class);
        $adapter->resolve($this->draft(TaxConvention::NoneDeclared, mixedLines: true));
    }

    public function test_rating_resolves_by_component_and_correction_preserves_verified_original_rate(): void
    {
        $originals = new readonly class extends OriginalTaxSnapshotRepository
        {
            public function __construct() {}

            public function findAndVerify(TaxCorrectionRequest $request): array
            {
                return [new TaxSnapshot(
                    'original', TaxSnapshotKind::Standard, TaxMode::Exclusive,
                    'RU', 'RU_VAT_20', '0.2000', new DateTimeImmutable('2019-01-01T00:00:00Z'),
                    new DateTimeImmutable('2025-12-31T00:00:00Z'), null, 'edufy.ru_tax_policy', 'ru-tax-2019', 'input', 'evidence',
                ), 'digital_credits'];
            }
        };
        $adapter = new EdufyRatingTaxSnapshotAdapter(new RussianTaxCalculator, new RatingComponentTaxCategoryRepository, $originals,
            static fn (string $seller, DateTimeImmutable $point, string $category): TaxComputationInput => new TaxComputationInput($seller, $point, $category, 'vat_exempt_edu_149',
                'standard', 'nk_rf_art_149_edu_license', 'Л-001'));
        $today = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $education = $adapter->resolve(new TaxResolutionRequest(self::SELLER, 'test', 'account', 'RU', 'edu.licensed.math', 'RUB', $today, 'in'));
        $digital = $adapter->resolve(new TaxResolutionRequest(self::SELLER, 'test', 'account', 'RU', 'ai.credits.basic', 'RUB', $today, 'in'));
        self::assertSame('0.0000', $education->rate);
        self::assertSame('0.2200', $digital->rate);

        $originalPoint = new DateTimeImmutable('2025-12-31T00:00:00Z');
        $correction = static fn (string $digest): TaxCorrectionRequest => new TaxCorrectionRequest(
            self::SELLER, 'test', 'occurrence', 'original', $digest, $originalPoint, $today, 'return', 'RU', '1000', '800', 'correction',
        );
        [$original] = $originals->findAndVerify($correction(''));
        $policy = $adapter->resolveCorrection($correction(CanonicalJson::digest($original)));
        self::assertSame('original_rate', $policy->treatment);
        self::assertSame('ru-tax-2019', $policy->policyVersion);
        self::assertSame('0.2000', $policy->selectedRate->rate);
        $this->expectException(DomainException::class);
        $adapter->resolveCorrection($correction(str_repeat('a', 64)));
    }

    public function test_retention_clamps_years_and_includes_the_last_fractional_second(): void
    {
        $calc = new StatutoryRetentionCalculator;
        $issueDate = new DateTimeImmutable('2026-01-15T00:00:00Z');
        foreach (DocumentType::cases() as $type) {
            $end = $calc->until($type->value, (int) $issueDate->format('Y'), 3);
            self::assertSame('accounting_primary', $calc->category($type->value));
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

    public function test_commerce_container_resolves_both_phases(): void
    {
        $harness = new class('test_commerce_container_resolves_both_phases') extends ServiceTestCase {};
        try {
            $app = $harness->createApplication();
            foreach ([
                'caller_context' => CallerContext::class,
                'financial_session_admission' => FinancialSessionAdmission::class,
                'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
                'financial_authority_evidence' => FinancialAuthorityEvidence::class,
                'event_publisher' => EventPublisher::class,
                'rating_tax_snapshot' => TaxSnapshotPort::class,
                'document_tax_snapshot' => DocumentTaxSnapshotPort::class,
                'document_renderer' => DocumentRenderer::class,
                'document_storage' => DocumentStorage::class,
                'document_delivery' => EdufyEdoDocumentDelivery::class,
            ] as $key => $contract) {
                self::assertInstanceOf($app['config']->get('edufy-billing-host.bindings.'.$key), $app->make($contract));
            }

            $groups = $app['config']->get('edufy-billing-host.rls.scope_groups');
            self::assertCount(8, $groups);
            self::assertSame(152, array_sum(array_map(static fn ($group) => count($group['tables'] ?? $group['parents']), $groups)));
            self::assertFalse($app['config']->get('edufy-billing-host.rls.enforce_for_table_owner'));
        } finally {
            HandleExceptions::flushState($this);
        }
    }

    /** @param array<string, Builder> $tables */
    private function bindingStore(string $seller, array $tables): DocumentRenderBindingStore
    {
        $this->connection->method('table')->willReturnCallback(static fn (string $table): Builder => $tables[$table]);
        $this->connection->method('transaction')->willReturnCallback(fn (\Closure $read) => $read($this->connection));
        $callers = $this->createStub(CallerContext::class);
        $callers->method('current')->willReturn(new Caller($seller, 'test', 'installation', 'actor'));

        return new DocumentRenderBindingStore($callers);
    }

    private function draft(
        TaxConvention $convention,
        DiscountTaxOrder $order = DiscountTaxOrder::DiscountBeforeTax,
        DocumentType $type = DocumentType::Invoice,
        bool $mixedLines = false,
        array $sellerSnapshot = ['taxPoint' => '2025-12-31T20:00:00Z', 'taxRegime' => 'vat_exempt_edu_149', 'verifiedEducationLicense' => 'Л-001'],
    ): TaxSnapshotRequest {
        $lines = [new DocumentLineBasis('education', 'ob1', 'edu.licensed.math', '1', '5.01', 500, 1, '', '0')];
        if ($mixedLines) {
            $lines[] = new DocumentLineBasis('digital', 'ob2', 'ai.credits.basic', '1', '10.03', 1000, 3, '', '0');
        }

        return new TaxSnapshotRequest(
            self::SELLER, 'test', 'draft', 1, $type, 'economic', 1, 'basis', 'input',
            'ru_tax_snapshot.v1', 'RU', 'RUB', 2, $convention, 'half_even', $order, $lines, [], $sellerSnapshot,
        );
    }
}
