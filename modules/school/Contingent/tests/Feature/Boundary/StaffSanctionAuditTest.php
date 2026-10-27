<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Contingent\Infrastructure\Moderation\StaffSanctionAudit;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Domain\Models\School;

final class StaffSanctionAuditTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_legacy_manual_and_event_provenance_are_observed_without_restoration(): void
    {
        $school = School::factory()->create()->id;
        $legacy = $this->staff($school, true);
        $platformLegacy = $this->staff($school, true);
        $manual = $this->staff($school);
        $eventOwned = $this->staff($school, true);
        $this->scope($school, fn () => (new PlatformBanStaffMembershipWriter)->deactivateForSchool($legacy->user_id, $school));
        $this->scope(null, fn () => (new PlatformBanStaffMembershipWriter)->deactivateAllForUser($platformLegacy->user_id));
        $this->scope($school, fn () => (new PlatformBanStaffMembershipWriter(sanctionEvents: true))->deactivateForSchool($eventOwned->user_id, $school));
        $this->coverage($school);
        $this->ground($school, $legacy->user_id, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $before = $this->scope($school, fn () => SchoolStaff::query()->orderBy('id')->get()->toArray());

        $page = $this->page($school);
        $rows = array_column($page['rows'], null, 'staff_id');
        self::assertSame('verified_at_fences', $page['coverage']);
        foreach ([$legacy, $platformLegacy, $manual] as $row) {
            self::assertSame('unproven', $rows[$row->id]['provenance']);
            self::assertSame('none', $rows[$row->id]['owner_ground_at_fence']);
            self::assertSame('preserve', $rows[$row->id]['action']);
        }
        self::assertSame('event_token_present', $rows[$eventOwned->id]['provenance']);
        self::assertSame('preserve', $rows[$eventOwned->id]['action']);
        self::assertSame($before, $this->scope($school, fn () => SchoolStaff::query()->orderBy('id')->get()->toArray()));
        self::assertFalse(config('contingent.sanction_projection_complete'));

        // An explicit same-state dismissal invalidates event provenance; dates cannot distinguish it.
        $this->scope($school, fn () => SchoolStaff::query()->whereKey($eventOwned->id)->update(['is_active' => false]));
        $rows = array_column($this->page($school)['rows'], null, 'staff_id');
        self::assertSame('unproven', $rows[$eventOwned->id]['provenance']);
    }

    public function test_owner_ground_observation_respects_overlap_scope_generation_and_tombstones(): void
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        $this->coverage($school);
        $overlap = $this->staff($school);
        $platform = $this->staff($school);
        $stale = $this->staff($school);
        $deleted = $this->staff($school);
        $foreign = $this->staff($school);
        $this->ground($school, $overlap->user_id);
        $this->ground($school, $overlap->user_id, ['sanction_status' => 'expired']);
        $this->ground(null, $platform->user_id);
        $this->ground($school, $stale->user_id, ['snapshot_id' => (string) Str::uuid7()]);
        $this->ground($school, $deleted->user_id, ['deleted' => true]);
        $this->ground($other, $foreign->user_id, ['snapshot_id' => (string) Str::uuid7()]);
        $rows = array_column($this->page($school)['rows'], null, 'staff_id');
        foreach ([$overlap, $platform] as $row) {
            self::assertSame('active', $rows[$row->id]['owner_ground_at_fence']);
        }
        foreach ([$stale, $deleted, $foreign] as $row) {
            self::assertSame('none', $rows[$row->id]['owner_ground_at_fence']);
        }
        self::assertSame(['preserve'], array_values(array_unique(array_column($rows, 'action'))));
    }

    public function test_unverified_coverage_never_reports_absence(): void
    {
        $school = School::factory()->create()->id;
        $this->staff($school);
        self::assertSame('unknown', $this->page($school)['rows'][0]['owner_ground_at_fence']);
        $this->coverage($school);
        $baseline = $this->scope($school, fn () => SanctionProjectionRun::query()->findOrFail($school)->getAttributes());
        foreach ([
            ['phase' => 'snapshot'], ['phase' => 'replay'], ['phase' => 'invalid'],
            ['source_epoch' => (string) Str::uuid7()], ['expires_at' => now('UTC')->subSecond()],
            ['position' => '9'], ['target_watermark' => null], ['snapshot_id' => null],
            ['target_watermark' => '11', 'position' => '11'],
        ] as $change) {
            $this->scope($school, fn () => SanctionProjectionRun::query()->whereKey($school)->update(array_replace($baseline, $change)));
            $page = $this->page($school);
            self::assertSame('unverified', $page['coverage'], json_encode($change));
            self::assertSame('unknown', $page['rows'][0]['owner_ground_at_fence']);
            self::assertNull($page['school_watermark']);
            self::assertSame('preserve', $page['rows'][0]['action']);
        }
        $this->scope($school, fn () => SanctionProjectionRun::query()->whereKey($school)->update($baseline));
        $this->scope(null, fn () => SanctionProjectionRun::query()->whereKey('platform')->delete());
        self::assertSame('unverified', $this->page($school)['coverage']);
        $this->coverage($school);
        DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => null]);
        self::assertSame('unknown', $this->page($school)['rows'][0]['owner_ground_at_fence']);
    }

    public function test_bounded_keyset_resume_and_operator_output_preserve_scope_and_secrets(): void
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        $members = [$this->staff($school), $this->staff($school), $this->staff($school)];
        $active = $this->staff($school, true);
        $foreign = $this->staff($other);
        $this->coverage($school);
        $this->scope($school, fn () => SchoolStaff::query()->whereKey($members[0]->id)->update(['sanction_restore_token' => (string) Str::uuid7()]));
        $secret = $this->scope($school, fn () => SchoolStaff::query()->findOrFail($members[0]->id)->sanction_restore_token);
        $ids = array_map(fn ($row) => $row->id, $members);
        sort($ids);
        $this->scope($other, function () use ($school, $other, $ids, $active, $foreign, $secret): void {
            self::assertSame(0, Artisan::call('contingent:staff-sanction-audit', ['--school' => $school, '--page-size' => '2']));
            $output = Artisan::output();
            $page = json_decode(explode("\n", $output)[0], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(array_slice($ids, 0, 2), array_column($page['rows'], 'staff_id'));
            self::assertSame($ids[1], $page['next_after']);
            self::assertFalse($page['page_exhausted']);
            self::assertStringContainsString('--after='.$ids[1], $output);
            foreach ([$secret, 'private-owner-cursor', $active->id, $foreign->id] as $value) {
                self::assertStringNotContainsString($value, $output);
            }
            self::assertSame($other, app(TenantContext::class)->key()->id);
        });
        DB::disconnect();
        $last = $this->page($school, $ids[1], 2);
        self::assertSame([$ids[2]], array_column($last['rows'], 'staff_id'));
        self::assertNull($last['next_after']);
        self::assertTrue($last['page_exhausted']);
        self::assertSame([], $this->page($school, $ids[2], 2)['rows']);
    }

    public function test_audit_enforces_read_only_repeatable_read_and_rejects_outer_transactions(): void
    {
        $school = School::factory()->create()->id;
        $this->staff($school);
        $settings = null;
        DB::listen(function (QueryExecuted $query) use (&$settings): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "idt_school_staff"')) {
                $settings = DB::selectOne("SELECT current_setting('transaction_read_only') AS mode, current_setting('transaction_isolation') AS isolation");
            }
        });
        $this->page($school);
        self::assertSame('on', $settings->mode);
        self::assertSame('repeatable read', $settings->isolation);
        self::assertSame(0, DB::transactionLevel());
        DB::beginTransaction();
        try {
            self::assertSame(1, Artisan::call('contingent:staff-sanction-audit', ['--school' => $school]));
            self::assertStringContainsString('no reconciliation was applied', Artisan::output());
            self::assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
    }

    public function test_operator_rejects_invalid_arguments(): void
    {
        $school = School::factory()->create()->id;
        foreach ([[], ['--school' => 'bad'], ['--school' => $school, '--after' => ''],
            ['--school' => $school, '--after' => 'bad'], ['--school' => $school, '--page-size' => '0'],
            ['--school' => $school, '--page-size' => '501'], ['--school' => $school, '--page-size' => '1.5'],
        ] as $arguments) {
            self::assertSame(2, Artisan::call('contingent:staff-sanction-audit', $arguments));
        }
        $this->scope($school, function () use ($school): void {
            try {
                app(StaffSanctionAudit::class)->page($school, pageSize: 501);
            } catch (LogicException) {
                return;
            }
            self::fail('The service must enforce its own bound.');
        });
    }

    public function test_service_cannot_switch_its_callers_tenant(): void
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        $this->expectException(LogicException::class);
        $this->scope($other, fn () => app(StaffSanctionAudit::class)->page($school));
    }

    private function scope(?string $school, callable $call): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $call);
    }

    private function page(string $school, ?string $after = null, int $size = 100): array
    {
        return $this->scope($school, fn () => app(StaffSanctionAudit::class)->page($school, $after, $size));
    }

    private function staff(string $school, bool $active = false): SchoolStaff
    {
        return $this->scope($school, fn () => SchoolStaff::factory()->create([
            'school_id' => $school, 'user_id' => (string) Str::uuid7(), 'is_active' => $active,
            'fired_at' => $active ? null : now()->subYear(),
        ]));
    }

    private function coverage(string $school): void
    {
        $epoch = (string) Str::uuid7();
        DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => $epoch]);
        foreach ([null, $school] as $scope) {
            $this->scope($scope, fn () => SanctionProjectionRun::query()->updateOrCreate(['id' => $scope ?? 'platform'], [
                'school_id' => $scope, 'phase' => 'complete', 'attempt_id' => (string) Str::uuid7(),
                'snapshot_id' => (string) Str::uuid7(), 'source_epoch' => $epoch,
                'snapshot_watermark' => '10', 'target_watermark' => '10', 'position' => '10',
                'expires_at' => now('UTC')->addDay(), 'cursor' => 'private-owner-cursor',
            ]));
        }
    }

    private function ground(?string $school, string $user, array $overrides = []): void
    {
        $this->scope($school, fn () => SanctionProjectionRecord::query()->create(array_replace([
            'id' => (string) Str::uuid7(), 'school_id' => $school, 'user_id' => $user,
            'snapshot_id' => SanctionProjectionRun::query()->find($school ?? 'platform')?->snapshot_id,
            'kind' => $school === null ? 'platform_ban' : 'teaching_suspension',
            'sanction_status' => 'active', 'sanction_revision' => 1, 'deleted' => false,
        ], $overrides)));
    }
}
