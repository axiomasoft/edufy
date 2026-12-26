<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Relay;

use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\BilliumRust\TransactionGuard;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;

final readonly class WindowPublisher
{
    public function __construct(
        private RecordSourceInput $inputs,
        private SealWindow $sealer,
        private RustOverageUsageRelay $relay,
        private DeliveryStore $store,
        private BillableFeed $feed,
    ) {}

    public function publish(BillableWindow $window, int $generation): ?WindowManifest
    {
        TransactionGuard::assertTx0();
        $db = DB::connection('commerce');
        $stored = $db->table('trf_manifest_deliveries')->where(SourceWindowCloseConsumer::key($window->id, $generation))->value('receipt_ref');
        if ($stored === null) {
            return null;
        }
        $close = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        $source = new Ref('edufy', 'service', 'ai');
        $scope = ['space_id' => $window->spaceId, 'window_id' => $window->id, 'source_ref' => $source->key()];
        $partitions = $db->table('trf_window_sources')->where($scope)->pluck('input_partition');
        if ($partitions->isEmpty()) {
            return null;
        }
        $partition = $partitions->sole();
        $existing = $this->feed->manifest($window, $generation);
        $inputs = $db->table('trf_source_inputs as i')
            ->leftJoin('trf_usage_revisions as v', fn ($join) => $join->on('v.space_id', '=', 'i.space_id')->on('v.id', '=', 'i.fact_revision_id'))
            ->where(['i.space_id' => $window->spaceId, 'i.window_id' => $window->id, 'i.source_ref' => $source->key(), 'i.input_partition' => $partition])
            ->select('i.source_seq', 'i.input_digest', 'v.digest as fact_digest');
        if ($existing !== null) {
            $inputs->where('source_seq', '<=', $close['producer_seq_watermark']);
        }
        $pairs = [];
        $facts = [];
        foreach ($inputs->orderBy('source_seq')->cursor() as $input) {
            $pairs[] = [(string) $input->source_seq, $input->input_digest];
            $facts[] = [(string) $input->source_seq, $input->fact_digest ?? $input->input_digest];
        }
        if (! self::complete($close, $facts)) {
            return null;
        }
        if ($existing !== null) {
            $manifest = json_decode($existing->payload, true, flags: JSON_THROW_ON_ERROR);
            foreach ($manifest['inputs'] as $input) {
                if ($input['input_partition'] === $partition && $input['digest'] === DeliveryDigest::pairs($pairs)) {
                    return $existing;
                }
            }
            throw new DomainException('sealed_manifest_source_conflict');
        }
        $unpositioned = $db->table('trf_usage_revisions as v')->join('trf_decision_snapshots as s',
            fn ($join) => $join->on('s.space_id', '=', 'v.space_id')->on('s.id', '=', 'v.snapshot_id'))
            ->where(['v.space_id' => $window->spaceId, 'v.source_ref' => $source->key()])
            ->whereJsonContains('s.body->windows', [['id' => $window->id]])
            ->whereNotExists(fn ($query) => $query->select('i.fact_revision_id')->from('trf_source_inputs as i')
                ->whereColumn('i.space_id', 'v.space_id')->whereColumn('i.fact_revision_id', 'v.id')
                ->where(['i.window_id' => $window->id, 'i.input_partition' => $partition]))->exists();
        if ($unpositioned) {
            return null;
        }
        $count = count($pairs);
        $this->inputs->attest($window->spaceId, $window->id, $partition, $source, $generation,
            $count ? '1' : null, $count ? (string) $count : null, (string) $count,
            DeliveryDigest::pairs($pairs), new DateTimeImmutable($close['closed_at']));

        $cursor = $this->store->cursor($window);
        while ($lines = $this->feed->readAfter($window, $cursor)) {
            foreach ($lines as $line) {
                $this->store->record($line, $this->relay->ingest($window, $line));
                $cursor = $line->outSeq;
            }
        }

        $result = $this->sealer->seal($window->spaceId, $window->id);
        if ($result->manifest === null && $result->reason !== 'busy') {
            throw new DomainException($result->reason ?? 'source_completeness_pending');
        }

        return $result->manifest;
    }

    /** @param list<array{string,string}> $pairs */
    public static function complete(array $close, array $pairs): bool
    {
        if (count($pairs) > $close['facts_count']) {
            throw new DomainException('source_count_conflict');
        }
        $level = [];
        foreach ($pairs as $i => $pair) {
            if ($pair[0] !== (string) ($i + 1)) {
                return false;
            }
            $level[] = hash('sha256', "\x00".json_encode($pair, JSON_THROW_ON_ERROR), true);
        }
        if (count($pairs) < $close['facts_count'] || count($pairs) !== $close['producer_seq_watermark']) {
            return false;
        }
        while (count($level) > 1) {
            $next = [];
            for ($i = 0; $i < count($level); $i += 2) {
                $next[] = hash('sha256', "\x01".$level[$i].($level[$i + 1] ?? $level[$i]), true);
            }
            $level = $next;
        }
        if (($level === [] ? null : bin2hex($level[0])) !== $close['facts_merkle_digest']) {
            throw new DomainException('source_merkle_digest_conflict');
        }

        return true;
    }
}
