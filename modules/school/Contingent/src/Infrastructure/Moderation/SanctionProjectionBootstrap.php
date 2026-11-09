<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Application\Ports\Moderation\SanctionProjectionSource;
use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\StaffSanction;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Explicitly invoked preparation, with one bounded page per call. No job or subscription is installed.
 * Loading facts never changes memberships or invents restore provenance, including replay and deletion.
 * The authenticated owner client is the only source; boolean teaching checks cannot implement this port.
 */
final readonly class SanctionProjectionBootstrap
{
    public function __construct(private SanctionProjectionSource $source, private TenantContext $tenant) {}

    public function restart(?string $schoolId): void
    {
        $this->assertScope($schoolId);
        DB::transaction(function () use ($schoolId): void {
            SanctionProjectionCoverage::lock();
            $run = SanctionProjectionRun::query()->findOrNew($schoolId ?? 'platform');
            $run->forceFill(['id' => $schoolId ?? 'platform', 'school_id' => $schoolId, 'phase' => 'snapshot',
                'attempt_id' => (string) Str::uuid7(),
                'snapshot_id' => null, 'source_epoch' => null, 'snapshot_watermark' => null,
                'target_watermark' => null, 'position' => null, 'last_sanction_id' => null,
                'expires_at' => null, 'continuation' => null, 'cursor' => null, 'pages' => 0,
                'reconciliation_after_id' => null, 'reconciliation_complete' => false])->save();
        });
    }

    /** Returns snapshot/replay/complete. A completed run's next advance starts another bounded replay pass. */
    public function advance(?string $schoolId, int $pageSize = 100): string
    {
        $this->assertScope($schoolId);
        if ($pageSize < 1 || $pageSize > 500) {
            throw new LogicException('Sanction projection page size must be between 1 and 500.');
        }
        $checkpoint = null;
        $requestEpoch = null;
        $resetObserved = false;
        try {
            $checkpoint = DB::transaction(function () use ($schoolId, &$requestEpoch): SanctionProjectionRun {
                SanctionProjectionCoverage::lock();
                $requestEpoch = DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch');
                $run = SanctionProjectionRun::query()->find($schoolId ?? 'platform');
                if ($run === null || $run->phase === 'invalid') {
                    throw new LogicException('Explicit sanction projection restart required.');
                }
                if ($run->phase === 'complete') {
                    $run->phase = 'replay';
                    $run->target_watermark = null;
                    $run->reconciliation_after_id = null;
                    $run->reconciliation_complete = false;
                    $run->save();
                }

                return $run;
            });
            if ($checkpoint->expires_at !== null && now('UTC')->gte($checkpoint->expires_at)) {
                throw new SanctionProjectionRestartRequired('Sanction projection generation expired.');
            }
            // D-22: fetch before taking SQL locks, then compare the durable attempt and page under the lock.
            $snapshot = $checkpoint->phase === 'snapshot';
            $page = $snapshot
                ? $this->source->snapshot($schoolId, $checkpoint->continuation, $pageSize)
                : $this->source->changes($schoolId, $checkpoint->cursor, $pageSize);
            $resetObserved = is_string($page['source_epoch'] ?? null) && Str::isUuid($page['source_epoch'])
                && $requestEpoch !== null && $page['source_epoch'] !== $requestEpoch;

            return DB::transaction(function () use ($schoolId, $pageSize, $checkpoint, $snapshot, $page, $requestEpoch): string {
                SanctionProjectionCoverage::lock();
                $run = SanctionProjectionRun::query()->find($schoolId ?? 'platform');
                if (! $this->sameCheckpoint($run, $checkpoint)) {
                    throw new LogicException('Sanction projection advanced or restarted during the owner request; discard this response.');
                }
                $currentEpoch = DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch');
                if ($currentEpoch !== $requestEpoch && $currentEpoch !== ($page['source_epoch'] ?? null)) {
                    throw new LogicException('Sanction source changed during the owner request; discard this response.');
                }
                $this->metadata($run, $page, $schoolId);
                if ($snapshot) {
                    $this->snapshotPage($run, $page, $schoolId, $pageSize);
                } else {
                    $this->replayPage($run, $page, $schoolId, $pageSize);
                }
                $run->pages++;
                $run->save();

                return $run->phase;
            });
        } catch (Throwable $error) {
            // Failed effects and progress roll back together. A former proof must not survive a failed poll.
            DB::transaction(function () use ($schoolId, $error, $checkpoint, $resetObserved, $requestEpoch): void {
                SanctionProjectionCoverage::lock();
                if (($error instanceof SanctionProjectionRestartRequired || $resetObserved)
                    && DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch') === $requestEpoch) {
                    // A reset also invalidates a racing old-epoch pass that committed while this request ran.
                    // A newer observed epoch is preserved when a delayed old request fails.
                    DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => null]);
                }
                $current = SanctionProjectionRun::query()->find($schoolId ?? 'platform');
                if ($checkpoint === null || ! $this->sameCheckpoint($current, $checkpoint)) {
                    return;
                }
                SanctionProjectionRun::query()->whereKey($schoolId ?? 'platform')->update(['phase' => 'invalid']);
            });
            throw $error;
        }
    }

    private function metadata(SanctionProjectionRun $run, array $page, ?string $schoolId): void
    {
        if (! is_array($page['covered_scope'] ?? null) || count($page['covered_scope']) !== 2
            || ($page['covered_scope']['type'] ?? null) !== ($schoolId === null ? 'platform' : 'school')
            || ! array_key_exists('id', $page['covered_scope']) || $page['covered_scope']['id'] !== $schoolId
            || ! is_string($page['snapshot_id'] ?? null) || ! Str::isUuid($page['snapshot_id'])
            || ! is_string($page['source_epoch'] ?? null) || ! Str::isUuid($page['source_epoch'])
            || ! is_bool($page['complete'] ?? null) || ! is_string($page['expires_at'] ?? null)) {
            throw new LogicException('Invalid sanction projection generation or covered scope.');
        }
        $this->decimal($page['snapshot_watermark'] ?? null);
        $this->decimal($page['watermark'] ?? null);
        $expires = Carbon::parse($page['expires_at'])->toImmutable();
        if (now('UTC')->gte($expires)) {
            throw new SanctionProjectionRestartRequired('Sanction projection generation expired.');
        }
        if ($run->snapshot_id === null) {
            $run->fill(['snapshot_id' => $page['snapshot_id'], 'source_epoch' => $page['source_epoch'],
                'snapshot_watermark' => $page['snapshot_watermark'], 'position' => $page['snapshot_watermark'], 'expires_at' => $expires]);
            DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => $page['source_epoch']]);
        } elseif ($run->snapshot_id !== $page['snapshot_id'] || $run->source_epoch !== $page['source_epoch']
            || $run->snapshot_watermark !== $page['snapshot_watermark'] || ! $run->expires_at->equalTo($expires)
            || DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch') !== $run->source_epoch) {
            throw new SanctionProjectionRestartRequired('Sanction projection generation or source changed.');
        }
    }

    private function snapshotPage(SanctionProjectionRun $run, array $page, ?string $schoolId, int $pageSize): void
    {
        if ($page['watermark'] !== $run->snapshot_watermark || ! is_array($page['records'] ?? null)
            || ! array_is_list($page['records']) || count($page['records']) > $pageSize
            || ! array_key_exists('continuation', $page)
            || ($page['complete'] ? $page['continuation'] !== null : ! $this->token($page['continuation']))
            || ! $this->token($page['replay_cursor'] ?? null)
            || (! $page['complete'] && ($page['records'] === [] || $page['continuation'] === $run->continuation))) {
            throw new LogicException('Incomplete or inconsistent sanction snapshot page.');
        }
        foreach ($page['records'] as $record) {
            $this->record($record, $run, $schoolId, snapshot: true);
            if ($run->last_sanction_id !== null && strcmp($record['sanction_id'], $run->last_sanction_id) <= 0) {
                throw new LogicException('Sanction snapshot enumeration repeated or regressed.');
            }
            $run->last_sanction_id = $record['sanction_id'];
        }
        $run->continuation = $page['continuation'];
        $run->cursor = $page['replay_cursor'];
        if ($page['complete']) {
            $run->phase = 'replay'; // even an empty/final snapshot is never a completion proof by itself
        }
    }

    private function replayPage(SanctionProjectionRun $run, array $page, ?string $schoolId, int $pageSize): void
    {
        if (! is_array($page['changes'] ?? null) || ! array_is_list($page['changes']) || count($page['changes']) > $pageSize
            || ! $this->token($page['cursor'] ?? null)
            || ($run->target_watermark !== null && $run->target_watermark !== $page['watermark'])
            || SanctionProjectionCoverage::compare($page['watermark'], $run->position) < 0
            || (! $page['complete'] && ($page['changes'] === [] || $page['cursor'] === $run->cursor))) {
            throw new LogicException('Sanction replay changed its fixed watermark or failed to advance.');
        }
        $run->target_watermark = $page['watermark'];
        foreach ($page['changes'] as $change) {
            $position = $change['position'] ?? null;
            $this->decimal($position);
            if (SanctionProjectionCoverage::compare($position, $run->position) <= 0
                || SanctionProjectionCoverage::compare($position, $run->target_watermark) > 0) {
                throw new LogicException('Sanction replay position is outside its fixed pass.');
            }
            $this->record($change['record'] ?? null, $run, $schoolId, snapshot: false);
            $run->position = $position;
        }
        $run->cursor = $page['cursor'];
        if ($page['complete']) {
            $run->position = $run->target_watermark; // other scopes' positions are intentionally absent
            $run->phase = 'complete';
        } elseif (SanctionProjectionCoverage::compare($run->position, $run->target_watermark) >= 0) {
            throw new LogicException('Incomplete sanction replay exhausted its watermark.');
        }
    }

    private function record(mixed $facts, SanctionProjectionRun $run, ?string $schoolId, bool $snapshot): void
    {
        $fields = ['sanction_id', 'user_id', 'school_id', 'scope', 'kind', 'sanction_status', 'sanction_revision', 'deleted'];
        if (! is_array($facts) || array_diff($fields, array_keys($facts)) !== [] || array_diff(array_keys($facts), $fields) !== []
            || ! is_string($facts['sanction_id']) || ! Str::isUuid($facts['sanction_id'])
            || ! is_string($facts['user_id']) || ! Str::isUuid($facts['user_id'])
            || $facts['school_id'] !== $schoolId || $facts['scope'] !== ($schoolId === null ? 'platform' : 'school')
            || $facts['kind'] !== ($schoolId === null ? 'platform_ban' : 'teaching_suspension')
            || ! in_array($facts['sanction_status'], ['active', 'revoked', 'expired'], true)
            || ! is_int($facts['sanction_revision']) || $facts['sanction_revision'] < 1 || ! is_bool($facts['deleted'])) {
            throw new LogicException('Invalid owner sanction projection record.');
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['contingent.staff_sanctions:'.$facts['user_id']]);
        $old = SanctionProjectionRecord::query()->find($facts['sanction_id']);
        $local = StaffSanction::query()->find($facts['sanction_id']);
        foreach ([$old, $local] as $known) {
            if ($known !== null && ($known->user_id !== $facts['user_id'] || $known->school_id !== $schoolId || $known->kind !== $facts['kind'])) {
                throw new LogicException('Sanction identity or tenant changed.');
            }
            if ($known !== null && $known->sanction_revision === $facts['sanction_revision']
                && ($known->sanction_status !== $facts['sanction_status'] || $known->deleted !== $facts['deleted'])) {
                throw new LogicException('Conflicting facts for the same sanction revision.');
            }
        }
        if ($old !== null && $old->sanction_revision > $facts['sanction_revision']) {
            if ($snapshot) {
                throw new SanctionProjectionRestartRequired('Sanction source revision regressed.');
            }

            return; // per-sanction stale replay is inert, while its source position still advances
        }
        $record = $old ?? new SanctionProjectionRecord;
        $record->fill(['id' => $facts['sanction_id'], 'user_id' => $facts['user_id'], 'school_id' => $schoolId,
            'snapshot_id' => $run->snapshot_id, 'kind' => $facts['kind'], 'sanction_status' => $facts['sanction_status'],
            'sanction_revision' => $facts['sanction_revision'], 'deleted' => $facts['deleted']])->save();
    }

    private function assertScope(?string $schoolId): void
    {
        if ($schoolId !== null && ! Str::isUuid($schoolId)) {
            throw new LogicException('Sanction projection requires an explicit school UUID or platform scope.');
        }
        $this->tenant->assertKey($schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId));
    }

    private function sameCheckpoint(?SanctionProjectionRun $current, SanctionProjectionRun $checkpoint): bool
    {
        return $current !== null && $current->attempt_id === $checkpoint->attempt_id
            && $current->pages === $checkpoint->pages && $current->phase === $checkpoint->phase
            && $current->cursor === $checkpoint->cursor && $current->continuation === $checkpoint->continuation;
    }

    private function token(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 4096;
    }

    private function decimal(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,19})$/D', $value) !== 1) {
            throw new LogicException('Invalid source-wide sanction position.');
        }
    }
}
