<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Relay;

use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\CarrierScope;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Delivery\DeliveryDigest;

final class DeliveryStore implements DeliveryEvidence
{
    public function cursor(BillableWindow $window): string
    {
        return (string) (DB::connection('commerce')->table('trf_feed_cursors')->where([
            'space_id' => $window->spaceId, 'feed_key' => 'billium/'.$window->id,
        ])->value('observed_through') ?? '0');
    }

    public function record(BillableLine $line, string $factDigest): void
    {
        $db = DB::connection('commerce');
        $db->transaction(function () use ($line, $factDigest, $db): void {
            $key = ['space_id' => $line->spaceId, 'feed_key' => 'billium/'.$line->windowId];
            $cursors = $db->table('trf_feed_cursors');
            $cursors->insertOrIgnore($key + ['observed_through' => '0', 'observed_at' => now()]);
            $cursor = (string) $cursors->where($key)->lockForUpdate()->firstOrFail()->observed_through;
            if (bccomp($line->outSeq, bcadd($cursor, '1', 0), 0) > 0) {
                throw new DomainException('delivery_cursor_gap');
            }
            $identity = ['space_id' => $line->spaceId, 'manifest_id' => $line->outboxId, 'destination' => 'billium.usage'];
            $evidence = $line->digest.'/'.$factDigest;
            $rows = $db->table('trf_manifest_deliveries');
            if (! $rows->insertOrIgnore($identity + ['receipt_ref' => $evidence])
                && $rows->where($identity)->soleValue('receipt_ref') !== $evidence) {
                throw new DomainException('delivery_receipt_conflict');
            }
            $db->table('trf_delivery_receipts')->insertOrIgnore(['space_id' => $line->spaceId,
                'consumer_key' => 'billium.usage', 'event_id' => $line->outboxId]);
            if (bccomp($cursor, $line->outSeq, 0) < 0) {
                $cursors->update(['observed_through' => $line->outSeq, 'observed_at' => now()]);
            }
        });
    }

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        $rows = CentralConnection::database(direct: true)->table('trf_outbox as o')
            ->join('trf_delivery_receipts as r', fn ($j) => $j->on('r.space_id', '=', 'o.space_id')->on('r.event_id', '=', 'o.id'))
            ->join('trf_manifest_deliveries as d', fn ($j) => $j->on('d.space_id', '=', 'o.space_id')->on('d.manifest_id', '=', 'o.id'))
            ->where(['o.space_id' => $window->spaceId, 'o.window_id' => $window->id,
                'r.consumer_key' => 'billium.usage', 'd.destination' => 'billium.usage'])
            ->where('o.out_seq', '<=', $through)->orderBy('o.out_seq')->select('o.out_seq', 'o.digest', 'd.receipt_ref')->cursor();
        $pairs = [];
        foreach ($rows as $row) {
            if ((string) $row->out_seq !== (string) (count($pairs) + 1) || ! str_starts_with($row->receipt_ref, $row->digest.'/')) {
                return new DeliveryAcknowledgement((string) count($pairs), null, true);
            }
            $pairs[] = [(string) $row->out_seq, $row->digest];
        }

        return new DeliveryAcknowledgement((string) count($pairs), DeliveryDigest::pairs($pairs));
    }

    public function predecessor(BillableLine $line): string
    {
        $row = DB::connection('commerce')->table('trf_outbox as o')->join('trf_manifest_deliveries as d',
            fn ($j) => $j->on('d.space_id', '=', 'o.space_id')->on('d.manifest_id', '=', 'o.id'))
            ->where(['o.space_id' => $line->spaceId, 'o.window_id' => $line->windowId, 'o.line_key' => $line->lineKey,
                'o.export_revision' => bcsub($line->exportRevision, '1', 0), 'd.destination' => 'billium.usage'])->soleValue('d.receipt_ref');

        return explode('/', $row, 2)[1];
    }

    public static function publish(string $event, int $version, array $identity, array $payload): void
    {
        $db = DB::connection('commerce');
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode([$event, $version, $identity], JSON_THROW_ON_ERROR))->toString();
        $now = now();
        $db->table('carrier_outbox')->insertOrIgnore(CarrierScope::columns(app(TenantContext::class)->key()) + [
            'id' => $id, 'name' => $event, 'schema_version' => $version, 'owner_module' => 'Billing',
            'actor_type' => 'system', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'next_attempt_at' => $now,
        ]);
    }
}
