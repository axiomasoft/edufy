<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Relay;

use Billing\Domain\Tax\StatutoryRetentionCalculator;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Contracts\Contracts\Codec;
use Billium\Documents\Contracts\DocumentFinalizationService;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentRenderService;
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
use Billium\Rating\Contracts\RatingBooking;
use Billium\Rating\Contracts\RatingPreparer;
use Billium\Rating\Data\Rating\BookRatedBasis;
use Billium\Rating\Data\Rating\PreparedRating;
use Billium\Rating\Data\Rating\PrepareRating;
use Billium\Usage\Contracts\AggregationService;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Data\Commands\RecordSourceCompleteness;
use Billium\Usage\Data\FreezeAggregate;
use Billium\Usage\Data\SourceCompleteness;
use Billium\Usage\Data\WindowSelector;
use Billium\Usage\Enums\CompletenessStatus;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tariffler\Quotas\Data\WindowManifest;

final readonly class PeriodBilling
{
    public function __construct(private EdufyMerchantCredentials $authority, private SourceCompletenessIntake $completeness,
        private AggregationService $aggregation, private RatingPreparer $rating, private RatingBooking $booking,
        private Ledger $ledger, private DocumentFinalizationService $finalizer, private LegalDocumentIssuer $issuer,
        private DocumentRenderService $renders, private DocumentRenderer $renderer) {}

    public function bill(WindowManifest $manifest): void
    {
        EdufyDispatchEgress::assertTx0();
        $db = DB::connection('commerce');
        $key = ['space_id' => $manifest->spaceId, 'manifest_id' => $manifest->windowId, 'destination' => 'billium.period.'.$manifest->generation];
        if ($db->table('trf_manifest_deliveries')->where($key)->where('receipt_ref', $manifest->digest)->exists()) {
            return;
        }
        $sealed = $db->table('trf_window_manifests')->where(['space_id' => $manifest->spaceId, 'window_id' => $manifest->windowId,
            'generation' => $manifest->generation])->soleValue('digest');
        if ($sealed !== $manifest->digest || $sealed !== hash('sha256', $manifest->payload)) {
            throw new DomainException('unconfirmed_window_manifest');
        }
        $body = json_decode($manifest->payload, true, flags: JSON_THROW_ON_ERROR);
        $seller = $body['seller_ref']['external_id'];
        $env = $body['environment'];
        $codec = Codec::forRevision('2027-01');
        $digest = 'sha256:'.$manifest->digest;
        // The seller pins schedule occurrences, attribution, tax/document profiles and the source-wide evidence sequence.
        $period = $this->authority->claims('overage-period', [config('billium.installation_ref'), $seller, $env, $digest]);
        $start = self::micros($body['window_start']);
        $end = self::micros($body['window_end']);
        $mark = self::micros($body['watermark']);
        $seq = $period['evidenceSeq'];
        $payload = ['sourceRef' => 'tariffler', 'evidenceSeq' => $seq, 'status' => 'complete',
            'rangeStartMicros' => $start, 'rangeEndMicros' => $end, 'watermarkMicros' => $mark, 'repairOrReplayRef' => $digest];
        $this->completeness->record(new RecordSourceCompleteness($seller, $env,
            new SourceCompleteness('tariffler', $seq, CompletenessStatus::Complete, $start, $end, $mark, $digest, $codec->digest($payload))));
        $accounts = $period['accounts'];
        if (! is_array($accounts) || $accounts === []) {
            throw new DomainException('missing_period_accounts');
        }
        $expected = $this->quantities($manifest, $accounts);
        foreach ($accounts as $terms) {
            $account = $terms['attribution']['billingAccountRef'];
            $identity = [$seller, $account, $manifest->windowId, $manifest->generation];
            $id = hash('sha256', $codec->canonicalize($identity));
            $group = $terms['attribution'];
            unset($group['effectiveAt']);
            $group['agreementRevision'] = (string) $group['agreementRevision'];
            $group += ['mappingRef' => $terms['mappingRef'], 'periodRef' => $body['period_ref']];
            $window = new WindowSelector($seller, $env, 'ai_credits_overage', 'ai_credits_overage/1', $group, $start, $end);
            $snapshot = $this->aggregation->freeze(new FreezeAggregate($window, commandKey: 'freeze-'.$id))->body();
            if (bccomp($snapshot['quantity'], bcdiv($expected[$account], '10000', 4), 9) !== 0) {
                throw new DomainException('billium_aggregate_manifest_mismatch');
            }
            $component = $group['componentRef'];
            $prepared = $this->rating->prepare(new PrepareRating($terms['occurrenceRef'], $account,
                $codec->canonicalize($terms['attribution']), $group['agreementRevision'], $terms['inputsDigest'], $digest,
                [['componentRef' => $component, 'snapshotRef' => $snapshot['snapshotRef'], 'priceRef' => $terms['priceRef'],
                    'priceVersion' => $terms['priceVersion']]], noChargeReason: bccomp($snapshot['quantity'], '0', 9) === 0 ? 'zero_usage' : null,
                jurisdictionHint: 'RU'));
            if (! $prepared instanceof PreparedRating) {
                throw new DomainException('overage_rating_pending');
            }
            $receipt = $this->booking->book(new BookRatedBasis($prepared, 'book-'.$id));
            if ($receipt->obligationRef === null) {
                if ($receipt->outcome->value !== 'no_charge' || $receipt->grossMinor !== '0') {
                    throw new DomainException('overage_booking_pending');
                }

                continue;
            }
            $scope = new BillingAccountScope($seller, $env, $account);
            $invoice = 'invoice-'.$id;
            $tax = self::money($prepared->draft->taxMinor);
            $this->ledger->createInvoice(new CreateInvoice('draft-'.$id, $scope, $invoice, $group['customerRef'],
                [new InvoiceLineInput($receipt->obligationRef, $tax)]))->orThrow();
            $rated = $prepared->draft->lines[0];
            $line = new DocumentLineBasis('credits', $receipt->obligationRef, $component, $snapshot['quantity'], $terms['unitPriceDecimal'],
                self::money($rated->netMinor), 0, $rated->taxCode, $rated->taxRate, 'AI credits '.$digest);
            $docs = $this->documents($scope, $invoice, $id, $digest, $line, $terms, $body['window_end']);
            DeliveryStore::publish('billing.overage.billed', 1, $identity, ['seller_ref' => $seller, 'billing_account_ref' => $account,
                'window_id' => $manifest->windowId, 'source_generation' => $manifest->generation, 'manifest_digest' => $manifest->digest,
                'invoice_ref' => $invoice, 'invoice_document_ref' => $docs['invoice'], 'act_document_ref' => $docs['act']]);
        }
        $db->table('trf_manifest_deliveries')->insertOrIgnore($key + ['receipt_ref' => $manifest->digest]);
    }

    /** Sum effective replacement lines through this immutable generation, including zero replacements. */
    private function quantities(WindowManifest $manifest, array $accounts): array
    {
        $expected = [];
        foreach ($accounts as $terms) {
            $account = $terms['attribution']['billingAccountRef'];
            if (isset($expected[$account])) {
                throw new DomainException('duplicate_period_account');
            }
            $expected[$account] = '0';
        }
        $rows = DB::connection('commerce')->table('trf_outbox')
            ->where(['space_id' => $manifest->spaceId, 'window_id' => $manifest->windowId])
            ->where('out_seq', '<=', $manifest->outThrough)->distinct('line_key')
            ->orderBy('line_key')->orderByDesc('export_revision')->select('quantity', 'payload')->cursor();
        foreach ($rows as $row) {
            $account = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['commercial_mapping']['billingAccountRef'];
            if (! isset($expected[$account])) {
                throw new DomainException('period_account_omitted');
            }
            $expected[$account] = bcadd($expected[$account], $row->quantity, 0);
        }

        return $expected;
    }

    private function documents(BillingAccountScope $billing, string $invoice, string $id, string $digest, DocumentLineBasis $line,
        array $terms, string $end): array
    {
        $scope = new DocumentScope($billing->sellerRef, $billing->environment);
        $reporting = (new DateTimeImmutable($end))->setTimezone(new DateTimeZone('UTC'))->modify('-1 microsecond');
        $year = $reporting->format('Y');

        $docs = [];
        foreach ([DocumentType::Invoice, DocumentType::Act] as $type) {
            $hold = app(StatutoryRetentionCalculator::class)->until($type->value, (int) $year,
                (int) config('edufy-billing-host.documents.statutory_retention_years_after_reporting_year.'.$type->value, 5));
            $ref = $type->value.'-'.$id;
            $economic = $docs['invoice'] ?? $invoice;
            $this->finalizer->createDraft(new CreateDocumentDraft($scope, $ref, $type, $economic, 1, $digest,
                $terms['profileRef'], $terms['profileVersion'], 'RUB', 2, TaxConvention::Exclusive, 'half_up',
                DiscountTaxOrder::DiscountBeforeTax, [$line], $terms['buyerSnapshot'], [
                    'taxPoint' => $end, 'reportingPeriodEnd' => $reporting->format('Y-m-d'), 'billingAccountRef' => $billing->billingAccountRef,
                ] + ($terms['documentScope'] ?? [])));
            $approved = $this->finalizer->finalizeWithTaxPort($scope, $ref)->finalization->approvedSnapshotDigest;
            // The invoice issuer participates in Ledger::issueInvoice with the reserved legal number.
            $issued = $type === DocumentType::Invoice
                ? $this->issuer->issueInvoiceDocument(new IssueLegalDocument('issue-'.$ref, $billing, $invoice, $invoice, 1, $ref,
                    $approved, 'ru_standard_invoice', $year))
                : $this->issuer->issueClosingDocument(new IssueClosingDocument('issue-'.$ref, $scope, $type, $economic, 1, $ref,
                    $approved, 'ru_standard_act', $year));
            $issued->orThrow();
            $docs[$type->value] = $issued->body['legalDocumentRef'];
            $render = $this->renders->requestRender(new RequestDocumentRender($scope, 'render-'.$ref, $docs[$type->value],
                'ru-primary', 'v1', $terms['templateDigest'], 'ru', $this->renderer->rendererName(),
                $this->renderer->rendererVersion(), $terms['rendererDigest'], retentionPinnedUntil: $hold));
            if ($render->blobRef === null) {
                EdufyDispatchEgress::assertTx0();
                $render = $this->renders->executeRender($scope, $render->renderRequestRef)->render;
            }
            if ($render->blobRef === null) {
                throw new DomainException('overage_document_storage_pending');
            }
        }

        return $docs;
    }

    private static function micros(string $at): int
    {
        $date = new DateTimeImmutable($at);

        return $date->getTimestamp() * 1000000 + (int) $date->format('u');
    }

    private static function money(string $value): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($result) ? $result : throw new DomainException('document_minor_units_out_of_range');
    }
}
