<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use stdClass;

final readonly class RustDocumentListQuery
{
    /** @return Collection<int,stdClass> */
    public function rows(Connection $db, string $seller, string $account, string $environment, array $payload,
        DateTimeImmutable $from, DateTimeImmutable $until): Collection
    {
        // Issuance sets updated_at to the event's issue instant. A seller sequence is unique and numeric.
        $rows = $db->table('commerce.bil_document_projections as d')
            ->where('d.seller_ref', $seller)
            ->where(static fn ($q) => $q->where('d.billing_account_ref', $account)
                ->orWhereExists(static fn ($b) => $b->selectRaw('1')->from('commerce.bil_document_render_bindings as b')
                    ->whereColumn('b.seller_ref', 'd.seller_ref')->whereColumn('b.legal_document_ref', 'd.legal_document_ref')
                    ->where(['b.environment' => $environment, 'b.billing_account_ref' => $account])))
            ->whereIn('d.document_type', $payload['document_types'])
            ->whereIn('d.status', ['issued', 'corrected', 'voided'])
            ->where('d.updated_at', '>=', $from)->where('d.updated_at', '<', $until)
            ->when($payload['cursor'] !== null, static fn ($q) => $q->where('d.source_seq', '<', $payload['cursor']))
            ->orderByDesc('d.source_seq')->limit($payload['limit'] + 1)
            ->get(['d.*', 'd.source_seq as id', 'd.updated_at as issued_at']);

        // The frozen projection omits the legal number and tax breakdown. Read the local issuance metadata in bulk.
        $ids = $rows->map(static fn ($row) => BilliumProjectionConsumer::eventId($seller, (int) $row->id));
        $events = $db->table('carrier_outbox')->whereIn('id', $ids)->where('owner_module', 'billing')->pluck('payload', 'id');
        $numbers = $db->table('commerce.bil_document_render_bindings')
            ->where(['seller_ref' => $seller, 'environment' => $environment, 'billing_account_ref' => $account])
            ->whereIn('legal_document_ref', $rows->pluck('legal_document_ref'))->pluck('document_number', 'legal_document_ref');
        $replays = $db->table('commerce.bil_acquisitions')->where(['seller_ref' => $seller, 'shadow_only' => false])
            ->where('acquisition_kind', '<>', 'refund')->whereIn('invoice_ref', $rows->where('document_type', 'invoice')->pluck('economic_ref'))
            ->pluck('replay_payload', 'invoice_ref');
        foreach ($rows as $row) {
            $id = BilliumProjectionConsumer::eventId($seller, (int) $row->id);
            $event = json_decode($events[$id] ?? '{}', true, flags: JSON_THROW_ON_ERROR)['payload'] ?? [];
            $data = ($event['receipt'] ?? []) + $event;
            if ($row->billing_account_ref !== $account) {
                // A render binding grants access only to the artifact bound to the requesting account.
                $row->vaulter_file_ref = null;
            }
            $replay = $row->document_type === 'invoice'
                ? json_decode($replays[$row->economic_ref] ?? '{}', true, flags: JSON_THROW_ON_ERROR) : [];
            $row->legal_number = (string) ($numbers[$row->legal_document_ref] ?? $data['legal_number'] ?? $data['legalNumber']
                ?? $data['invoiceNo'] ?? $replay['legal_number'] ?? $row->legal_document_ref);
            $tax = (int) ($data['tax_minor'] ?? $data['taxMinor'] ?? $replay['tax_minor'] ?? 0);
            $row->tax_minor = $tax >= 0 && $tax <= $row->total_minor ? $tax : 0;
            $row->subtotal_minor = $row->total_minor - $row->tax_minor;
        }

        return $rows;
    }
}
