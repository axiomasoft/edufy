<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Database\RlsSessionContext;
use Billium\Documents\Contracts\DocumentFinalizationService;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentRenderService;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Contracts\LegalDocumentIssuer;
use Billium\Documents\Data\CreateDocumentDraft;
use Billium\Documents\Data\DocumentLineBasis;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\IssueClosingDocument;
use Billium\Documents\Data\IssueLegalDocument;
use Billium\Documents\Data\RequestDocumentRender;
use Billium\Documents\Enums\DiscountTaxOrder;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\TaxConvention;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Rating\Contracts\RatingBooking;
use Billium\Rating\Contracts\RatingPreparer;
use Billium\Rating\Data\Rating\BookRatedBasis;
use Billium\Rating\Data\Rating\PreparedRating;
use Billium\Rating\Data\Rating\PrepareRating;
use Billium\Schedule\Contracts\OccurrenceService;
use Billium\Schedule\Data\Commands\EnsureOccurrence;
use Billium\Schedule\Enums\OccurrencePurpose;
use Billium\Usage\Contracts\AggregationQueries;
use Billium\Usage\Contracts\AggregationService;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Contracts\Usage;
use Billium\Usage\Data\Commands\RecordSourceCompleteness;
use Billium\Usage\Data\FreezeAggregate;
use Billium\Usage\Data\SourceCompleteness;
use Billium\Usage\Data\WindowSelector;
use Billium\Usage\Enums\CompletenessStatus;
use DateTimeImmutable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

require_once __DIR__.'/BilliumCutoverProductionBindingTest.php';

final class BilliumUsageRatingOverageInvoiceTest extends TestCase
{
    use BilliumCommerceScenario;

    public function test_full_catalog_registers_all_versioned_reducers_and_policies_idempotently(): void
    {
        $seller = 'seller:school:'.Str::uuid();
        $this->startFinancialSession($seller);
        $catalog = app(BilliumUsageAndRatingSeeder::class);
        $this->app->call([$catalog, 'run']);
        $this->app->call([$catalog, 'run']);
        DB::transaction(function () use ($seller): void {
            RlsSessionContext::apply(DB::connection(), $this->caller);
            $scope = ['seller_ref' => $seller, 'environment' => 'test'];
            $policies = DB::table('commerce.billium_usage_aggregation_policy')->where($scope)->where('algorithm_version', 1)
                ->orderBy('metric_ref')->pluck('algorithm_id', 'metric_ref')->all();
            self::assertSame([
                'active_seats' => 'gauge_max',
                'ai_credits_overage' => 'additive_sum',
                'storage_gb_month' => 'gauge_max',
                'tutor_consultation_sec' => 'additive_sum',
            ], $policies);
            self::assertSame(['edufy.b2c', 'edufy.manual'], DB::table('commerce.billium_collection_dunning_policy')
                ->where($scope)->where('policy_version', 1)->orderBy('policy_ref')->pluck('policy_ref')->all());
        });
    }

    public function test_three_credit_facts_with_signed_completeness_book_one_obligation_and_store_both_pdfs(): void
    {
        $school = (string) Str::uuid();
        $seller = 'seller:school:'.$school;
        $this->startFinancialSession($seller);
        $account = 'acct:school:'.$school;
        $profile = (string) Str::uuid();
        $agreement = 'agreement-'.$school;
        $entity = (string) Str::uuid();
        $from = '2026-01-01T00:00:00Z';
        $to = '2026-02-01T00:00:00Z';
        DB::table('commerce.bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'school', 'owner_id' => $school,
            'entity_kind' => 'llc_private', 'legal_name' => 'Школа', 'inn' => '7701234567', 'kpp' => '770101001',
            'tax_regime' => 'osno', 'status' => 'verified', 'verified_by' => $this->canonicalActor(), 'verified_at' => $from]);
        DB::table('commerce.bil_billing_profiles')->insert(['id' => $profile, 'legal_entity_id' => $entity, 'billium_account_ref' => $account,
            'contract_number' => $agreement, 'contact_email' => 'school@example.test', 'created_at' => $from]);
        $catalog = app(BilliumUsageAndRatingSeeder::class);
        $prices = app(PriceVersionStore::class);
        $catalog->publishPrices($this->caller, $prices);
        $usage = app(Usage::class);
        $metric = $catalog->metricDefinition($seller, 'ai_credits_overage');
        $catalog->registerMetric($this->caller, $usage, $metric);
        $schedule = app(OccurrenceService::class);
        $catalog->registerSchedule($this->caller, $prices, $schedule, $agreement, new DateTimeImmutable($from));
        $component = 'ai_credits_overage:'.$agreement;
        $inputsDigest = DB::transaction(function () use ($component) {
            RlsSessionContext::apply(DB::connection(), $this->caller);

            return DB::table('commerce.billium_schedule_billing_schedule as s')->join('commerce.billium_schedule_billing_schedule_revision as r',
                'r.schedule_id', '=', 's.id')->where('s.component_ref', $component)->where('r.revision', 1)->value('r.inputs_digest');
        });
        $occurrence = $schedule->ensureOccurrence(new EnsureOccurrence($seller, 'test', $component, OccurrencePurpose::UsageSettlement,
            new DateTimeImmutable($from), new DateTimeImmutable($to), $component, 1, $inputsDigest))->body()['occurrenceRef'];

        $codec = Codec::forRevision('2027-01');
        $attribution = ['subjectRef' => $school, 'customerRef' => $school, 'billingAccountRef' => $account, 'componentRef' => $component,
            'agreementRef' => $agreement, 'agreementRevision' => 1, 'effectiveAt' => $from, 'attributionVersion' => 'host_snapshot/1'];
        $quantities = ['100.0001', '50.4999', '100.0000'];
        $manifest = $codec->digest([$school, $from, $to, $quantities]);
        foreach ($quantities as $i => $quantity) {
            $body = ['schema' => 'usage.fact.v2', 'sellerRef' => $seller, 'source' => 'tariffler', 'factId' => 'credit-'.$i, 'revision' => 1,
                'metricRef' => $metric->metricRef, 'metricVersion' => $metric->metricVersion, 'metricDigest' => $metric->digest,
                'unit' => 'credit', 'attribution' => $attribution, 'interval' => ['start' => $from, 'end' => $to],
                'eventAt' => '2026-01-15T12:00:00Z', 'receivedAt' => '2026-01-15T12:00:01Z',
                'value' => ['kind' => 'decimal', 'quantity' => $quantity], 'grouping' => [], 'billableStream' => $metric->billableStream,
                'provenance' => ['collector' => 'tariffler', 'sourceRef' => 'event-'.$i, 'sourceDigest' => $manifest, 'version' => '1']];
            $body['digest'] = $codec->digest($body);
            $this->signedClaims('usage-window', [$this->caller->installationRef, $seller, 'test', 'tariffler', $body['digest']], [
                'manifestDigest' => $manifest, 'profileId' => $profile, 'profileVersion' => 1, 'segment' => 'school',
                'agreementRevision' => 1, 'componentRef' => $component, 'subjectRef' => $school, 'validFrom' => $from, 'validUntil' => $to,
                'periodRef' => '2026-01', 'periodStart' => $from, 'periodEnd' => $to,
            ]);
            $usage->submitUsageFact($codec->decode($codec->canonicalize($body)));
        }
        $start = (new DateTimeImmutable($from))->getTimestamp() * 1000000;
        $end = (new DateTimeImmutable($to))->getTimestamp() * 1000000;
        $payload = ['sourceRef' => 'tariffler', 'evidenceSeq' => 1, 'status' => 'complete', 'rangeStartMicros' => $start,
            'rangeEndMicros' => $end, 'watermarkMicros' => $end, 'repairOrReplayRef' => $manifest];
        $evidence = new SourceCompleteness('tariffler', 1, CompletenessStatus::Complete, $start, $end, $end, $manifest, $codec->digest($payload));
        $command = new RecordSourceCompleteness($seller, 'test', $evidence);
        $completeness = app(SourceCompletenessIntake::class);
        try {
            $completeness->record($command);
            self::fail('Unsigned completeness admitted');
        } catch (ProblemException $e) {
            self::assertStringContainsString('window-manifest', $e->getMessage());
        }
        $this->signedClaims('window-manifest', [$this->caller->installationRef, $seller, 'test', $evidence->evidenceDigest], ['manifestDigest' => $manifest]);
        $completeness->record($command);
        $group = $attribution;
        unset($group['effectiveAt']);
        $group['agreementRevision'] = '1';
        $group += ['mappingRef' => 'school:'.$profile.':1', 'periodRef' => '2026-01'];
        $window = new WindowSelector($seller, 'test', $metric->metricRef, $metric->metricVersion, $group, $start, $end);
        $snapshot = app(AggregationService::class)->freeze(new FreezeAggregate($window, commandKey: 'freeze-'.$agreement))->body()['snapshotRef'];
        self::assertSame('250.5000', app(AggregationQueries::class)->snapshot($snapshot)['quantity']);

        $prepared = app(RatingPreparer::class)->prepare(new PrepareRating($occurrence, $account, $codec->canonicalize($attribution),
            '1', $inputsDigest, $manifest, [['componentRef' => $component, 'snapshotRef' => $snapshot,
                'priceRef' => 'ai_credits_overage', 'priceVersion' => 1]], jurisdictionHint: 'RU'));
        self::assertInstanceOf(PreparedRating::class, $prepared);
        self::assertSame('25050', $prepared->draft->netMinor);
        self::assertSame('5511', $prepared->draft->taxMinor);
        $receipt = app(RatingBooking::class)->book(new BookRatedBasis($prepared, 'book-'.$agreement));
        self::assertSame('30561', $receipt->grossMinor);
        self::assertSame('RUB', $receipt->currency);
        $documentScope = new DocumentScope($seller, 'test');
        $billingScope = new BillingAccountScope($seller, 'test', $account);
        $invoice = 'invoice-'.$school;
        app(Ledger::class)->createInvoice(new CreateInvoice('draft-'.$school, $billingScope, $invoice, $school,
            [new InvoiceLineInput($receipt->obligationRef, (int) $prepared->draft->taxMinor)]))->orThrow();

        $party = ['legalName' => 'Школа', 'taxId' => '7701234567', 'kpp' => '770101001', 'legalAddress' => 'Москва',
            'bankName' => 'Банк', 'bik' => '044525225', 'accountNumber' => '40702810000000000001',
            'corrAccount' => '30101810000000000225', 'taxRegime' => 'osno'];
        app(BilliumDocumentProfilesSeeder::class)->register(app(DocumentProfileRegistry::class), app(DocumentSeriesRegistry::class),
            $documentScope, $party, 1, '2026');
        $rated = $prepared->draft->lines[0];
        $line = new DocumentLineBasis('credits', $receipt->obligationRef, $component, '250.5000', '1.00', (int) $rated->netMinor, 0,
            $rated->taxCode, $rated->taxRate, 'AI credits '.$manifest);
        $files = $this->captureVaultUploads();
        $issuer = app(LegalDocumentIssuer::class);
        $finalizer = app(DocumentFinalizationService::class);
        $legalInvoice = null;
        foreach ([DocumentType::Invoice, DocumentType::Act] as $type) {
            $ref = 'final-'.$type->value.'-'.$school;
            $finalizer->createDraft(new CreateDocumentDraft($documentScope, $ref, $type, $legalInvoice ?? $invoice, 1, $manifest,
                'ru_b2b_school', 1, 'RUB', 2, TaxConvention::Exclusive, 'half_up', DiscountTaxOrder::DiscountBeforeTax, [$line], $party,
                ['taxPoint' => $to, 'reportingPeriodEnd' => '2026-01-31', 'billingAccountRef' => $account, 'school_scope_id' => $school]));
            $digest = $finalizer->finalizeWithTaxPort($documentScope, $ref)->finalization->approvedSnapshotDigest;
            $issued = $type === DocumentType::Invoice
                ? $issuer->issueInvoiceDocument(new IssueLegalDocument('issue-'.$ref, $billingScope, $invoice, $invoice, 1, $ref, $digest, 'ru_standard_invoice', '2026'))
                : $issuer->issueClosingDocument(new IssueClosingDocument('issue-'.$ref, $documentScope, $type, $legalInvoice, 1, $ref, $digest, 'ru_standard_act', '2026'));
            self::assertTrue($issued->accepted, $issued->detail);
            $doc = $issued->body['legalDocumentRef'];
            $legalInvoice ??= $doc;
            $renderer = app(DocumentRenderer::class);
            $service = app(DocumentRenderService::class);
            $render = $service->requestRender(new RequestDocumentRender($documentScope, 'render-'.$ref, $doc, 'ru-primary', 'v1',
                'accounting-v1', 'ru', $renderer->rendererName(), $renderer->rendererVersion(), 'renderer-p54'));
            $service->executeRender($documentScope, $render->renderRequestRef);
            self::assertNotNull(DB::table('commerce.bil_document_render_bindings')->where('legal_document_ref', $doc)->value('blob_ref'));
        }
        self::assertSame(['invoice', 'act'], $files->getArrayCopy());
    }

    private function captureVaultUploads(): \ArrayObject
    {
        $calls = new \ArrayObject;
        $root = dirname(__DIR__, 5);
        $operations = json_decode(file_get_contents($root.'/contracts/files/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $response = array_column($operations['operations'], 'examples', 'id')['files.documents.store_immutable']['response']['data']['result'];
        $client = new Client(['handler' => static function (RequestInterface $http) use ($response, $calls) {
            self::assertSame(0, DB::connection('commerce')->transactionLevel());
            $wire = json_decode((string) $http->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $payload = $wire['payload'];
            $bytes = base64_decode($payload['content_base64'], true);
            self::assertStringStartsWith('%PDF-', $bytes);
            self::assertSame(hash('sha256', $bytes), $payload['expected_sha256']);
            self::assertSame('2032-01-01T00:00:00.000000Z', $payload['legal_hold']['requested_until']);
            $calls[] = $payload['document_category'];
            $result = array_replace($response, ['node_id' => (string) Str::uuid7(), 'revision_id' => (string) Str::uuid7(),
                'sha256' => $payload['expected_sha256'], 'size_bytes' => strlen($bytes)]);

            return Create::promiseFor(new Response(200, [], json_encode(['operation_id' => $wire['operation_id'], 'status' => 'done',
                'revision' => 1, 'data' => ['result' => $result]], JSON_THROW_ON_ERROR)));
        }]);
        $previous = getenv('COMMERCE_FILES_ACTOR_CREDENTIAL');
        putenv('COMMERCE_FILES_ACTOR_CREDENTIAL=p54-files-actor');
        $this->beforeApplicationDestroyed(static fn () => putenv($previous === false ? 'COMMERCE_FILES_ACTOR_CREDENTIAL' : 'COMMERCE_FILES_ACTOR_CREDENTIAL='.$previous));
        $this->app->instance(HttpDocumentVaultClient::class, new HttpDocumentVaultClient(
            static fn () => new OwnerEndpoint('commerce', 'files', 'https://files.test', str_repeat('w', 32), testing: true),
            new ContractCatalog($root.'/contracts'), $client));
        $this->app->forgetInstance(VaulterDocumentStorage::class);

        return $calls;
    }
}
