<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\StaffSanction;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Durable, expiring proof of a bounded catch-up. Never sets a rollout/config activation flag. */
final class SanctionProjectionCoverage
{
    public static function lock(): void
    {
        // Also serializes proof invalidation/publication with inbox and membership effects.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['contingent.sanction_projection']);
    }

    public static function compare(string $left, string $right): int
    {
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    /** @return list<string> current owner snapshot IDs required by this terminal's kind-specific policy */
    public function assertRestorable(StaffSanction $sanction, bool $deleted = false): array
    {
        $snapshots = $this->snapshots($sanction->school_id);
        $record = SanctionProjectionRecord::query()->where('snapshot_id', $snapshots[array_key_last($snapshots)])->find($sanction->id);
        // Events carry no source cursor: an unseen terminal cannot extend the verified fence.
        if ($record === null || $record->sanction_revision !== $sanction->sanction_revision
            || $record->sanction_status !== $sanction->sanction_status || $record->deleted !== $deleted
            || $record->school_id !== $sanction->school_id
            || $record->user_id !== $sanction->user_id || $record->kind !== $sanction->kind) {
            $this->incomplete();
        }

        return $snapshots;
    }

    /** @return list<string> current, complete platform and exact-school generations */
    public function snapshots(?string $schoolId): array
    {
        $epoch = DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch');
        $platform = SanctionProjectionRun::query()->find('platform');
        $school = $schoolId === null ? $platform : SanctionProjectionRun::query()->find($schoolId);
        foreach ([$platform, $school] as $run) {
            if ($epoch === null || $run === null || $run->phase !== 'complete' || $run->source_epoch !== $epoch
                || $run->expires_at === null || now('UTC')->gte($run->expires_at)
                || $run->target_watermark === null || $run->position !== $run->target_watermark) {
                $this->incomplete();
            }
        }
        // A school pass cannot outrun its platform coverage. A single school or actor proves neither.
        if (self::compare($platform->target_watermark, $school->target_watermark) < 0) {
            $this->incomplete();
        }

        return array_values(array_unique([$platform->snapshot_id, $school->snapshot_id]));
    }

    /** Merge independently revisioned overlapping grounds, retaining every ID. */
    public function blocked(StaffSanction $sanction, array $snapshots): bool
    {
        $grounds = SanctionProjectionRecord::query()->whereIn('snapshot_id', $snapshots)->where('user_id', $sanction->user_id)->get()->keyBy('id');
        foreach (StaffSanction::query()->where('user_id', $sanction->user_id)->get() as $local) {
            $owner = $grounds->get($local->id);
            if ($owner === null || $local->sanction_revision > $owner->sanction_revision) {
                $grounds->put($local->id, $local);
            } elseif ($local->sanction_revision === $owner->sanction_revision
                && ($local->sanction_status !== $owner->sanction_status || $local->kind !== $owner->kind)) {
                throw new LogicException('Conflicting facts for the same sanction revision.');
            }
        }

        return $grounds->contains(fn ($ground): bool => $ground->id !== $sanction->id
            && ! ($ground->deleted ?? false) && $ground->sanction_status === 'active'
            && ($sanction->kind !== 'platform_ban' || $ground->kind === 'platform_ban'));
    }

    private function incomplete(): never
    {
        throw new RuntimeException('Contingent sanction projection is incomplete; retry this event after authoritative backfill and watermark verification.');
    }
}
