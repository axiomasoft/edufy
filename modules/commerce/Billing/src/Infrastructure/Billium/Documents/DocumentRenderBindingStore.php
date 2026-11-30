<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Database\RlsSessionContext;
use Billium\Documents\Data\RecordDocumentDeliveryAttempt;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\TaxSnapshotRequest;
use Billium\Documents\Internal\Canonical\CanonicalJson;
use Closure;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use stdClass;

final readonly class DocumentRenderBindingStore
{
    public function __construct(private CallerContext $callers) {}

    public static function assertOutsideTransaction(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('Document vault operations require SQL transaction level zero');
            }
        }
    }

    public function taxPoint(TaxSnapshotRequest $request): string
    {
        $row = $this->billiumRead($request->sellerRef, $request->environment, static fn (Connection $db) =>
            $db->table('billium_document_finalization')->where([
                'seller_ref' => $request->sellerRef,
                'environment' => $request->environment,
                'finalization_ref' => $request->finalizationRef,
                'finalization_revision' => $request->finalizationRevision,
                'basis_digest' => $request->basisDigest,
                'input_digest' => $request->inputDigest,
            ])->first(['terms_snapshot', 'created_at']));
        if ($row === null) {
            throw new DomainException('Frozen document finalization was not found');
        }
        $terms = json_decode($row->terms_snapshot, true, flags: JSON_THROW_ON_ERROR);

        return $terms['taxPoint'] ?? $terms['tax_point'] ?? $terms['reportingPeriodEnd'] ?? $terms['reporting_period_end'] ?? $row->created_at;
    }

    public function issue(RenderDocumentInput $input): stdClass
    {
        $issue = $this->billiumRead($input->sellerRef, $input->environment, static fn (Connection $db) =>
            $db->table('billium_document_legal')->where([
                'seller_ref' => $input->sellerRef,
                'environment' => $input->environment,
                'legal_document_ref' => $input->legalDocumentRef,
                'approved_snapshot_digest' => $input->approvedSnapshotDigest,
                'document_revision' => $input->documentRevision,
            ])->first(['issued_at', 'legal_number', 'document_type', 'linked_invoice_ref', 'original_legal_document_ref']));
        if ($issue === null || $issue->legal_number !== $input->legalNumber || $issue->document_type !== $input->documentType->value) {
            throw new DomainException('Frozen legal document was not found');
        }

        return $issue;
    }

    public function assertDeliveryDocument(RecordDocumentDeliveryAttempt $attempt, string $documentRef): void
    {
        $matches = $this->billiumRead($attempt->scope->sellerRef, $attempt->scope->environment, static fn (Connection $db) =>
            $db->table('billium_document_legal')->where([
                'seller_ref' => $attempt->scope->sellerRef,
                'environment' => $attempt->scope->environment,
                'id' => $attempt->legalDocumentId,
                'legal_document_ref' => $documentRef,
            ])->exists());
        if (!$matches) {
            throw new DomainException('Delivery attempt refers to another document');
        }
    }

    public function freeze(RenderDocumentInput $input, DateTimeImmutable $issuedAt, string $outputDigest): void
    {
        $requests = $this->billiumRead($input->sellerRef, $input->environment, static fn (Connection $db) =>
            $db->table('billium_document_render_request')->where([
                'seller_ref' => $input->sellerRef,
                'environment' => $input->environment,
                'legal_document_ref' => $input->legalDocumentRef,
                'approved_snapshot_digest' => $input->approvedSnapshotDigest,
                'document_revision' => $input->documentRevision,
                'template_id' => $input->templateId,
                'template_version' => $input->templateVersion,
                'template_digest' => $input->templateDigest,
                'locale' => $input->locale,
                'renderer_name' => EdufyDocumentRenderer::NAME,
                'renderer_version' => EdufyDocumentRenderer::VERSION,
                'state' => 'rendering',
            ])->get(['render_request_ref', 'render_key_digest', 'redacted_diagnostics']));

        $terms = $input->termsSnapshot;
        $account = self::billingAccount($terms['billingAccountRef'] ?? $terms['billing_account_ref'] ?? '');
        $periodEnd = $terms['reportingPeriodEnd'] ?? $terms['reporting_period_end'] ?? $issuedAt->format('Y-m-d');
        if (!is_string($periodEnd) || !preg_match('/\A\d{4}-\d{2}-\d{2}(?:[T ].*)?\z/', $periodEnd)) {
            throw new DomainException('Invalid frozen reporting period end');
        }
        $reportingDate = new DateTimeImmutable($periodEnd);
        [$scopeType, $scopeId] = self::vaultScope($input->sellerRef, $terms);
        $hold = $terms['extendedHoldUntil'] ?? $terms['extended_hold_until'] ?? null;
        $bindingWritten = false;
        foreach ($requests as $request) {
            $diagnostics = json_decode($request->redacted_diagnostics, true, flags: JSON_THROW_ON_ERROR);
            if (($diagnostics['assetRefs'] ?? []) !== $input->assetRefs) {
                continue;
            }
            $uploadKey = 'render:'.hash('sha256', CanonicalJson::encode([
                $input->sellerRef, $input->environment, $request->render_request_ref, $request->render_key_digest, $outputDigest,
            ]));
            $binding = [
                'legal_document_ref' => $input->legalDocumentRef,
                'document_number' => $input->legalNumber,
                'document_category' => $input->documentType->value,
                'reporting_year' => (int) $reportingDate->format('Y'),
                'billing_account_ref' => $account,
                'reporting_period_end' => $reportingDate->format('Y-m-d'),
                'issued_at' => $issuedAt->format('Y-m-d H:i:s.uP'),
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'operation_id' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $uploadKey),
                'output_digest' => $outputDigest,
                'extended_hold_until' => $hold,
            ];
            $this->bindings($input->sellerRef, $input->environment)->insertOrIgnore([
                'seller_ref' => $input->sellerRef, 'environment' => $input->environment, 'upload_key' => $uploadKey,
            ] + $binding);
            $bindingWritten = true;
        }
        if (!$bindingWritten) {
            throw new DomainException('No matching Billium render request for the frozen document');
        }
    }

    public function find(string $seller, string $environment, string $uploadKey): stdClass
    {
        $row = $this->binding($seller, $environment, $uploadKey)->first();

        return $row ?? throw new DomainException('Frozen document render binding was not found');
    }

    public function findBlob(string $seller, string $environment, string $blobRef): ?stdClass
    {
        return $this->bindings($seller, $environment)->where('blob_ref', $blobRef)->first();
    }

    public function retain(string $seller, string $environment, string $uploadKey, string $until): string
    {
        $query = $this->binding($seller, $environment, $uploadKey);
        (clone $query)->whereNull('retention_until')->update(['retention_until' => $until]);

        return (string) $query->value('retention_until');
    }

    public function extendRetention(string $seller, string $environment, string $uploadKey, string $until): void
    {
        $this->binding($seller, $environment, $uploadKey)
            ->where(static fn (Builder $q) => $q->whereNull('effective_hold_until')->orWhere('effective_hold_until', '<', $until))
            ->update(['effective_hold_until' => $until]);
    }

    public function stage(string $seller, string $environment, string $uploadKey, string $staged): void
    {
        $this->recordOnce($seller, $environment, $uploadKey, 'staged_upload_id', $staged);
    }

    public function attach(string $seller, string $environment, string $uploadKey, string $blob): void
    {
        $this->recordOnce($seller, $environment, $uploadKey, 'blob_ref', $blob);
    }

    private function recordOnce(string $seller, string $environment, string $uploadKey, string $field, string $value): void
    {
        $query = $this->binding($seller, $environment, $uploadKey);
        (clone $query)->whereNull($field)->update([$field => $value]);
        if ($query->value($field) !== $value) {
            throw new LogicException('Conflicting immutable render binding');
        }
    }

    private function binding(string $seller, string $environment, string $uploadKey): Builder
    {
        return $this->bindings($seller, $environment)->where('upload_key', $uploadKey);
    }

    private function bindings(string $seller, string $environment): Builder
    {
        return DB::connection(config('billium.connection'))->table('bil_document_render_bindings')
            ->where('seller_ref', $seller)->where('environment', $environment);
    }

    private function billiumRead(string $seller, string $environment, Closure $read): mixed
    {
        self::assertOutsideTransaction();
        $caller = $this->callers->current();
        if ($caller->sellerRef !== $seller || $caller->environment !== $environment) {
            throw new DomainException('Billium document scope mismatch');
        }
        $db = DB::connection(config('billium.connection'));

        return $db->transaction(static function () use ($db, $caller, $read): mixed {
            RlsSessionContext::apply($db, $caller);

            return $read($db);
        });
    }

    private static function billingAccount(string $account): string
    {
        $id = match (true) {
            str_starts_with($account, 'billing_account:') => substr($account, strlen('billing_account:')),
            str_starts_with($account, 'acct:school:') => substr($account, strlen('acct:school:')),
            default => $account,
        };
        if (!Str::isUuid($id)) {
            throw new DomainException('Frozen billing account UUID is required for document custody');
        }

        return 'billing_account:'.strtolower($id);
    }

    private static function vaultScope(string $seller, array $terms): array
    {
        $parts = explode(':', $seller, 3);
        $type = $terms['scopeType'] ?? $terms['scope_type'] ?? 'school';
        $id = $terms['scopeId'] ?? $terms['scope_id'] ?? $terms['school_scope_id'] ?? null;
        if (isset($parts[2]) && in_array($parts[1], ['school', 'ministry'], true)) {
            $type = $parts[1];
            $id = $parts[2];
        }
        if (!in_array($type, ['school', 'ministry'], true) || !is_string($id) || !Str::isUuid($id)) {
            throw new DomainException('Frozen school or ministry scope is required for document custody');
        }

        return [$type, strtolower($id)];
    }
}
