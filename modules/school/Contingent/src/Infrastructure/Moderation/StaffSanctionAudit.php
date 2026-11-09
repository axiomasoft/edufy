<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Local preparation only: owner facts cannot establish who deactivated legacy staff. */
final readonly class StaffSanctionAudit
{
    public function __construct(private TenantContext $tenant) {}

    /** A resume key bounds observation of live rows; it never proves enumeration or restoration eligibility. */
    public function page(string $schoolId, ?string $after = null, int $pageSize = 100): array
    {
        if (! Str::isUuid($schoolId) || ($after !== null && ! Str::isUuid($after)) || $pageSize < 1 || $pageSize > 500) {
            throw new LogicException('Expected school/resume UUIDs and a page size from 1 to 500.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Staff sanction audit requires no caller transaction.');
        }

        return DB::transaction(function () use ($schoolId, $after, $pageSize): array {
            // One consistent local observation, without blocking bootstrap or taking membership locks.
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $staff = SchoolStaff::query()->where('school_id', $schoolId)->where('is_active', false)
                ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')->limit($pageSize + 1)->get(['id', 'user_id', 'sanction_restore_token']);
            $more = $staff->count() > $pageSize;
            $staff = $staff->take($pageSize);
            $platform = SanctionProjectionRun::query()->find('platform');
            $school = SanctionProjectionRun::query()->find($schoolId);
            $verified = $this->verified($platform, $school);
            $blockedUsers = $verified && $staff->isNotEmpty()
                ? array_values(array_unique([
                    ...$this->activeBlockers($staff->pluck('user_id'))->whereNull('school_id')->where('snapshot_id', $platform->snapshot_id)->distinct()->pluck('user_id')->all(),
                    ...$this->activeBlockers($staff->pluck('user_id'))->where('school_id', $schoolId)->where('snapshot_id', $school->snapshot_id)->distinct()->pluck('user_id')->all(),
                ]))
                : [];

            return [
                'mode' => 'dry-run', 'school_id' => $schoolId,
                'coverage' => $verified ? 'verified_at_fences' : 'unverified',
                'platform_watermark' => $verified ? $platform->target_watermark : null,
                'school_watermark' => $verified ? $school->target_watermark : null,
                'rows' => $staff->map(fn (SchoolStaff $row): array => [
                    'staff_id' => $row->id, 'user_id' => $row->user_id,
                    'provenance' => $row->sanction_restore_token === null ? 'unproven' : 'event_token_present',
                    'owner_ground_at_fence' => ! $verified ? 'unknown' : (in_array($row->user_id, $blockedUsers, true) ? 'active' : 'none'),
                    'action' => 'preserve',
                ])->values()->all(),
                'next_after' => $more ? $staff->last()->id : null,
                'page_exhausted' => ! $more,
            ];
        });
    }

    /** @param Collection<int, mixed> $userIds */
    private function activeBlockers(Collection $userIds): Builder
    {
        return SanctionProjectionRecord::query()->whereIn('user_id', $userIds)->where('sanction_status', 'active')->where('deleted', false);
    }

    private function verified(?SanctionProjectionRun $platform, ?SanctionProjectionRun $school): bool
    {
        $epoch = DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch');
        foreach ([$platform, $school] as $run) {
            if ($epoch === null || $run === null || $run->phase !== 'complete' || $run->source_epoch !== $epoch
                || $run->snapshot_id === null || $run->expires_at === null || now('UTC')->gte($run->expires_at)
                || $run->target_watermark === null || $run->position !== $run->target_watermark) {
                return false;
            }
        }

        return SanctionProjectionCoverage::compare($platform->target_watermark, $school->target_watermark) >= 0;
    }
}
