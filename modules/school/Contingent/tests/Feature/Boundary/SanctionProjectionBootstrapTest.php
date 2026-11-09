<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Application\Ports\Moderation\SanctionProjectionSource;
use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Contingent\Infrastructure\Messaging\SanctionEventsSubscription;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Contingent\Infrastructure\Moderation\SanctionProjectionBootstrap;
use Contingent\Infrastructure\Moderation\SanctionProjectionRestartRequired;
use Contingent\Infrastructure\Moderation\StaffSanctionReconciliation;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use SchoolOrg\Domain\Models\School;

final class SanctionProjectionBootstrapTest extends ServiceTestCase
{
    use CommittedDatabase;

    private ScriptedSanctionProjectionSource $source;

    private string $epoch;

    private string $generation;

    private string $expires;

    private array $generations = [];

    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new ScriptedSanctionProjectionSource;
        $this->epoch = (string) Str::uuid7();
        $this->generation = (string) Str::uuid7();
        $this->expires = now('UTC')->addDay()->startOfSecond()->toAtomString();
    }

    public function test_operator_resume_budget(): void
    {
        [$school, $user] = $this->staffWorld();
        $other = School::factory()->create()->id;
        $first = $this->record($school, $user);
        $last = $this->record($school);
        $before = $this->staff($school, $user);
        $this->source->pages = [
            $this->snapshot($school, [$first], false), $this->snapshot($school, [$last]),
            $this->replay($school, [['position' => '11', 'record' => array_replace($first, ['sanction_revision' => 2])]], '12', false),
            $this->replay($school, [], '12'),
        ];
        $this->scope($other, function () use ($school, $other): void {
            [$exit, $output] = $this->operator(['--school' => $school, '--restart' => true, '--page-size' => '1']);
            self::assertSame(0, $exit);
            self::assertStringContainsString('phase=snapshot pages_this_invocation=1 total_pages=1', $output);
            self::assertStringContainsString('Resume:', $output);
            self::assertStringNotContainsString('snapshot-next', $output);
            self::assertSame($other, app(TenantContext::class)->key()->id);
            self::assertNull(SanctionProjectionRun::query()->find($school));
        });
        $attempt = $this->progress($school)->attempt_id;
        DB::disconnect();
        [$exit, $output] = $this->operator(['--school' => $school, '--page-size' => '1', '--max-pages' => '2']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('phase=replay pages_this_invocation=2 total_pages=3', $output);
        self::assertSame($attempt, $this->progress($school)->attempt_id);
        DB::disconnect();
        [$exit, $output] = $this->operator(['--school' => $school, '--page-size' => '1', '--max-pages' => '100']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('phase=complete pages_this_invocation=1 total_pages=4 position=12 target_watermark=12', $output);
        self::assertStringContainsString('Poll again:', $output);
        self::assertSame([
            ['snapshot', $school, null, 1], ['snapshot', $school, 'snapshot-next', 1],
            ['changes', $school, 'replay-start', 1], ['changes', $school, 'replay-next', 1],
        ], $this->source->calls);
        self::assertSame($before, $this->staff($school, $user));
        self::assertFalse(config('contingent.sanction_projection_complete'));
    }

    public function test_operator_empty_scopes(): void
    {
        $school = School::factory()->create()->id;
        $this->source->pages = [$this->snapshot($school, []), $this->replay($school, [], '10')];
        [$exit, $output] = $this->operator(['--school' => $school, '--restart' => true, '--max-pages' => '100']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('phase=complete', $output);
        self::assertStringContainsString('platform bans require a separate --platform pass', $output);
        self::assertNull($this->scope(null, fn () => SanctionProjectionRun::query()->find('platform')));
        $attempt = $this->progress($school)->attempt_id;
        $this->source->pages = [$this->snapshot(null, []), $this->replay(null, [], '10')];
        [$exit, $output] = $this->operator(['--platform' => true, '--restart' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('scope=platform phase=replay', $output);
        self::assertStringContainsString('Platform bans only', $output);
        self::assertSame('replay', $this->progress(null)->phase); // Empty snapshot alone is not a proof.
        self::assertSame(0, $this->operator(['--platform' => true])[0]);
        self::assertSame('complete', $this->progress(null)->phase);
        self::assertSame($attempt, $this->progress($school)->attempt_id);
        self::assertSame(2, $this->progress($school)->pages);
        self::assertSame([
            ['snapshot', $school, null, 100], ['changes', $school, 'replay-start', 100],
            ['snapshot', null, null, 100], ['changes', null, 'replay-start', 100],
        ], $this->source->calls);
    }

    public function test_operator_failed_owner(): void
    {
        [$school, $user] = $this->staffWorld();
        $this->load(null, []);
        $record = $this->record($school, $user);
        $secret = 'owner-secret-with-cursor-and-credential';
        $this->source->pages = [$this->snapshot($school, [$record], false), new RuntimeException($secret)];
        self::assertSame(0, $this->operator(['--school' => $school, '--restart' => true, '--page-size' => '1'])[0]);
        $attempt = $this->progress($school)->attempt_id;
        $other = School::factory()->create()->id;
        $this->scope($other, function () use ($school, $other, $secret): void {
            [$exit, $output] = $this->operator(['--school' => $school, '--max-pages' => '10']);
            self::assertSame(1, $exit);
            self::assertStringContainsString('phase=invalid pages_this_invocation=0 total_pages=1', $output);
            self::assertStringContainsString('Restart explicitly:', $output);
            self::assertStringNotContainsString($secret, $output);
            self::assertStringNotContainsString('snapshot-next', $output);
            self::assertStringNotContainsString('replay-start', $output);
            self::assertSame($other, app(TenantContext::class)->key()->id);
        });
        self::assertSame('complete', $this->progress(null)->phase);
        self::assertSame($attempt, $this->progress($school)->attempt_id);
        $calls = count($this->source->calls);
        self::assertSame(1, $this->operator(['--school' => $school])[0]);
        self::assertCount($calls, $this->source->calls); // Invalid checkpoints never retry the owner implicitly.
        self::assertTrue($this->staff($school, $user)['is_active']);
        self::assertNull($this->staff($school, $user)['sanction_restore_token']);
        $this->source->pages = [$this->snapshot($school, [$record]), $this->replay($school, [], '10')];
        self::assertSame(0, $this->operator(['--school' => $school, '--restart' => true, '--max-pages' => '2'])[0]);
        self::assertNotSame($attempt, $this->progress($school)->attempt_id);
    }

    public function test_operator_epoch_restart(): void
    {
        $school = School::factory()->create()->id;
        $this->load(null, []);
        $this->load($school, []);
        $attempt = $this->progress($school)->attempt_id;
        $this->source->pages = [new SanctionProjectionRestartRequired('secret owner reset response')];
        [$exit, $output] = $this->operator(['--school' => $school, '--max-pages' => '100']);
        self::assertSame(1, $exit);
        self::assertStringNotContainsString('secret owner reset response', $output);
        self::assertSame('invalid', $this->progress($school)->phase);
        self::assertNull(DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch'));
        $this->epoch = (string) Str::uuid7();
        $this->source->pages = [$this->snapshot($school, []), $this->replay($school, [], '10')];
        self::assertSame(0, $this->operator(['--school' => $school, '--restart' => true, '--max-pages' => '2'])[0]);
        self::assertNotSame($attempt, $this->progress($school)->attempt_id);
        self::assertSame($this->epoch, $this->progress($school)->source_epoch);
        self::assertNotSame($this->epoch, $this->progress(null)->source_epoch);
    }

    public function test_operator_wrong_scope(): void
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        foreach ([['--school' => $school], ['--platform' => true]] as $scope) {
            $this->source->pages = [$this->snapshot($other, [$this->record($other)])];
            [$exit, $output] = $this->operator($scope + ['--restart' => true, '--max-pages' => '10']);
            self::assertSame(1, $exit);
            self::assertStringContainsString('phase=invalid', $output);
            $run = $this->progress($scope['--school'] ?? null);
            self::assertSame(0, $run->pages);
            self::assertNull($run->snapshot_id);
        }
        self::assertCount(2, $this->source->calls);
        self::assertSame(0, $this->scope(null, fn () => SanctionProjectionRecord::query()->count()));
        self::assertSame(0, $this->scope($school, fn () => SanctionProjectionRecord::query()->count()));
    }

    public function test_operator_invalid_options(): void
    {
        $school = School::factory()->create()->id;
        $options = [[], ['--school' => ''], ['--school' => null, '--platform' => true], ['--school' => 'platform'], ['--school' => 'not-a-uuid'], ['--school' => $school, '--platform' => true]];
        foreach (['0', '501', '-1', '1.5', '1e2', '999999999999999999999'] as $size) {
            $options[] = ['--platform' => true, '--page-size' => $size];
        }
        foreach (['0', '101', '-1', '1.5'] as $maximum) {
            $options[] = ['--platform' => true, '--max-pages' => $maximum];
        }
        foreach ($options as $input) {
            self::assertSame(2, $this->operator($input + ['--restart' => true])[0], json_encode($input));
        }
        self::assertSame([], $this->source->calls);
        self::assertSame(0, $this->scope(null, fn () => SanctionProjectionRun::query()->count()));
    }

    public function test_operator_missing_checkpoint_and_config(): void
    {
        [$exit, $output] = $this->operator(['--platform' => true]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('phase=missing', $output);
        self::assertStringContainsString('--restart', $output);
        self::assertSame([], $this->source->calls);
        $secret = 'https://secret-credential@owner.invalid/private-cursor';
        $this->app->bind(SanctionProjectionSource::class, static fn () => throw new RuntimeException($secret));
        self::assertSame(1, Artisan::call('contingent:sanction-projection', ['--platform' => true, '--restart' => true]));
        $output = Artisan::output();
        self::assertStringNotContainsString($secret, $output);
        self::assertStringContainsString('Moderation endpoint, credential', $output);
    }

    public function test_operator_ambient_transaction(): void
    {
        DB::transaction(function (): void {
            [$exit, $output] = $this->operator(['--platform' => true, '--restart' => true]);
            self::assertSame(1, $exit);
            self::assertStringContainsString('outside any SQL transaction', $output);
        });
        self::assertSame([], $this->source->calls);
        self::assertNull($this->scope(null, fn () => SanctionProjectionRun::query()->find('platform')));
    }

    private function operator(array $options): array
    {
        $this->app->instance(SanctionProjectionSource::class, $this->source);
        $exit = Artisan::call('contingent:sanction-projection', $options);

        return [$exit, Artisan::output()];
    }

    public function test_pages_resume_after_disconnect_and_only_a_fixed_replay_fence_completes(): void
    {
        $school = School::factory()->create()->id;
        $first = $this->record($school);
        $last = $this->record($school);
        $this->source->pages = [
            $this->snapshot($school, [$first], complete: false),
            $this->snapshot($school, [$last]),
            $this->replay($school, [['position' => '11', 'record' => array_replace($first, ['sanction_status' => 'revoked', 'sanction_revision' => 2])]], '12', false),
            $this->replay($school, [], '12'),
        ];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        self::assertSame('snapshot', $this->advance($school, 1));
        self::assertSame('snapshot-next', $this->progress($school)->continuation);
        DB::disconnect();
        self::assertSame('replay', $this->advance($school, 1));
        self::assertSame('10', $this->progress($school)->position);
        self::assertSame('replay', $this->advance($school, 1));
        self::assertSame('12', $this->progress($school)->target_watermark);
        self::assertSame('11', $this->progress($school)->position);
        DB::disconnect();
        self::assertSame('complete', $this->advance($school, 1));
        self::assertSame('12', $this->progress($school)->position);
        self::assertSame(4, $this->progress($school)->pages);
        self::assertSame([
            ['snapshot', $school, null, 1], ['snapshot', $school, 'snapshot-next', 1],
            ['changes', $school, 'replay-start', 1], ['changes', $school, 'replay-next', 1],
        ], $this->source->calls);
        self::assertFalse(config('contingent.sanction_projection_complete'));
    }

    public function test_partial_school_or_platform_coverage_and_an_unseen_terminal_never_restore(): void
    {
        [$school, $user] = $this->staffWorld();
        $active = $this->record($school, $user);
        $this->deliver($active);
        $terminal = array_replace($active, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $before = $this->staff($school, $user);
        $this->load($school, [$terminal]);
        $this->assertIncomplete($terminal);
        self::assertSame($before, $this->staff($school, $user));
        self::assertSame(1, $this->inboxCount());
        $this->load(null, []);
        self::assertSame('restored', $this->deliver($terminal));
        self::assertSame('duplicate', $this->deliver($terminal));
        self::assertTrue($this->staff($school, $user)['is_active']);
        $new = $this->record($school, $user);
        $this->deliver($new);
        config()->set('contingent.sanction_projection_complete', true); // an arbitrary activation flag is insufficient
        $this->assertIncomplete(array_replace($new, ['sanction_status' => 'revoked', 'sanction_revision' => 2]));
        self::assertSame(3, $this->inboxCount());
        self::assertFalse($this->staff($school, $user)['is_active']);
    }

    public function test_snapshot_and_replay_facts_preserve_legacy_inactivity_and_never_mint_restore_tokens(): void
    {
        [$school, $user] = $this->staffWorld();
        $inactive = (string) Str::uuid7();
        $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $inactive, 'is_active' => false, 'fired_at' => now()->subDay()]));
        $legacy = $this->record($school, $inactive);
        $active = $this->record($school, $user);
        $before = $this->staff($school, $inactive);
        $this->source->pages = [$this->snapshot($school, [$legacy, $active]), $this->replay($school, [
            ['position' => '11', 'record' => array_replace($legacy, ['sanction_status' => 'revoked', 'sanction_revision' => 2])],
        ], '11')];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->advance($school);
        $this->advance($school);
        $this->load(null, [], '11');
        self::assertSame($before, $this->staff($school, $inactive));
        self::assertTrue($this->staff($school, $user)['is_active']);
        self::assertNull($this->staff($school, $user)['sanction_restore_token']);
        self::assertSame('restoration_not_owned', $this->deliver(array_replace($legacy, ['sanction_status' => 'revoked', 'sanction_revision' => 2])));
        self::assertSame($before, $this->staff($school, $inactive));
        self::assertSame('stale', $this->deliver($legacy));
        self::assertSame(2, $this->scope($school, fn () => SanctionProjectionRecord::query()->count()));
    }

    public function test_unseen_overlapping_ground_blocks_and_last_owned_release_restores(): void
    {
        [$school, $user] = $this->staffWorld();
        $first = $this->record($school, $user);
        $overlap = $this->record($school, $user);
        $this->deliver($first);
        $token = $this->staff($school, $user)['sanction_restore_token'];
        $terminal = array_replace($first, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $this->load($school, [$terminal, $overlap]);
        $this->load(null, []);
        self::assertSame('restoration_blocked', $this->deliver($terminal));
        self::assertSame($token, $this->staff($school, $user)['sanction_restore_token']);
        self::assertSame('duplicate', $this->deliver($terminal));
        $last = array_replace($overlap, ['sanction_status' => 'expired', 'sanction_revision' => 2]);
        $this->source->pages = [$this->replay($school, [['position' => '11', 'record' => $last]], '11')];
        self::assertSame('complete', $this->advance($school));
        $this->assertIncomplete($last); // platform fence 10 cannot cover school fence 11
        $this->source->pages = [$this->replay(null, [], '11')];
        self::assertSame('complete', $this->advance(null));
        self::assertSame('restored', $this->deliver($last));
        self::assertNull($this->staff($school, $user)['sanction_restore_token']);
    }

    public function test_a_failed_page_rolls_back_all_records_and_progress_and_requires_explicit_restart(): void
    {
        $school = School::factory()->create()->id;
        $first = $this->record($school);
        $bad = $this->record($school);
        $bad['school_id'] = (string) Str::uuid7();
        $this->source->pages = [$this->snapshot($school, [$first, $bad])];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->assertRejected(fn () => $this->advance($school));
        self::assertSame('invalid', $this->progress($school)->phase);
        self::assertSame(0, $this->progress($school)->pages);
        self::assertNull($this->progress($school)->snapshot_id);
        self::assertSame(0, $this->scope($school, fn () => SanctionProjectionRecord::query()->count()));
        $this->assertRejected(fn () => $this->advance($school));
        self::assertCount(1, $this->source->calls);
    }

    public function test_generation_expiry_and_owner_restart_invalidate_old_proofs_across_scopes(): void
    {
        [$school, $user] = $this->staffWorld();
        $active = $this->record($school, $user);
        $this->deliver($active);
        $terminal = array_replace($active, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $this->load($school, [$terminal]);
        $this->load(null, []);
        $this->travelTo(now()->addDays(2));
        try {
            $this->assertIncomplete($terminal);
            $this->assertRejected(fn () => $this->advance($school));
            self::assertSame('invalid', $this->progress($school)->phase);
        } finally {
            $this->travelBack();
        }
        $this->load($school, [$terminal]);
        $this->load(null, []);
        $this->source->pages = [new SanctionProjectionRestartRequired('owner reset')];
        $this->assertRejected(fn () => $this->advance($school));
        self::assertNull(DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch'));
        $this->assertIncomplete($terminal);
        $this->epoch = (string) Str::uuid7();
        $this->load($school, [$terminal]);
        $this->assertIncomplete($terminal); // old platform epoch is still insufficient
        $this->load(null, []);
        self::assertSame('restored', $this->deliver($terminal));
    }

    public function test_changed_watermark_and_repeated_snapshot_ids_fail_closed(): void
    {
        $school = School::factory()->create()->id;
        $record = $this->record($school);
        $this->source->pages = [$this->snapshot($school, [$record], false), $this->snapshot($school, [$record])];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->advance($school);
        $this->assertRejected(fn () => $this->advance($school));
        self::assertSame(1, $this->progress($school)->pages);
        $this->load($school, [$record]);
        $this->source->pages = [
            $this->replay($school, [['position' => '11', 'record' => array_replace($record, ['sanction_revision' => 2, 'sanction_status' => 'revoked'])]], '12', false),
            $this->replay($school, [], '13'),
        ];
        $this->advance($school);
        $this->assertRejected(fn () => $this->advance($school));
        self::assertSame('invalid', $this->progress($school)->phase);
        self::assertSame('11', $this->progress($school)->position);
    }

    public function test_tombstones_duplicates_and_stale_replay_keep_every_revision_without_membership_effects(): void
    {
        [$school, $user] = $this->staffWorld();
        $record = $this->record($school, $user);
        $terminal = array_replace($record, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $deleted = array_replace($record, ['deleted' => true, 'sanction_revision' => 3]);
        $this->source->pages = [$this->snapshot($school, [$terminal]), $this->replay($school, [
            ['position' => '11', 'record' => $terminal], ['position' => '12', 'record' => $record], ['position' => '13', 'record' => $deleted],
        ], '13')];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->advance($school);
        self::assertSame('complete', $this->advance($school));
        $stored = $this->scope($school, fn () => SanctionProjectionRecord::query()->findOrFail($record['sanction_id']));
        self::assertSame(3, $stored->sanction_revision);
        self::assertTrue($stored->deleted);
        self::assertSame('stale', $this->deliver($record));
        self::assertSame('stale', $this->deliver($terminal));
        self::assertTrue($this->staff($school, $user)['is_active']);
        self::assertNull($this->staff($school, $user)['sanction_restore_token']);
    }

    public function test_response_from_a_replaced_attempt_cannot_publish_or_invalidate_the_new_attempt(): void
    {
        $school = School::factory()->create()->id;
        $this->source->pages = [$this->snapshot($school, [])];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $old = $this->progress($school)->attempt_id;
        $this->source->beforeResponse = fn () => $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->assertRejected(fn () => $this->advance($school));
        self::assertNotSame($old, $this->progress($school)->attempt_id);
        self::assertSame('snapshot', $this->progress($school)->phase);
        self::assertSame(0, $this->progress($school)->pages);
    }

    public function test_wrong_tenant_is_rejected_before_contacting_the_owner(): void
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        $this->assertRejected(fn () => $this->scope($other, fn () => $this->bootstrap()->restart($school)));
        $this->assertRejected(fn () => $this->scope($school, fn () => $this->bootstrap()->restart(null)));
        $this->assertRejected(fn () => $this->scope(null, fn () => $this->bootstrap()->advance($school)));
        self::assertSame([], $this->source->calls);
    }

    public function test_a_reset_observed_in_a_rejected_snapshot_still_invalidates_previous_scope_proofs(): void
    {
        $this->load(null, []);
        $school = School::factory()->create()->id;
        $this->epoch = (string) Str::uuid7();
        $bad = array_replace($this->record($school), ['sanction_revision' => 0]);
        $this->source->pages = [$this->snapshot($school, [$bad])];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->assertRejected(fn () => $this->advance($school));
        self::assertSame('complete', $this->progress(null)->phase);
        self::assertNull(DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch'));
        self::assertSame('invalid', $this->progress($school)->phase);
    }

    public function test_an_in_flight_initial_snapshot_cannot_overwrite_a_newly_observed_epoch(): void
    {
        $this->load(null, []);
        $school = School::factory()->create()->id;
        $newEpoch = (string) Str::uuid7();
        $this->source->pages = [$this->snapshot($school, [])];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        $this->source->beforeResponse = fn () => DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => $newEpoch]);
        $this->assertRejected(fn () => $this->advance($school));
        self::assertSame($newEpoch, DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch'));
        self::assertNull($this->progress($school)->snapshot_id);
        self::assertSame('invalid', $this->progress($school)->phase);
    }

    public function test_database_rejects_a_null_school_run_claiming_a_school_identifier(): void
    {
        try {
            $this->scope(null, fn () => DB::transaction(fn () => SanctionProjectionRun::query()->insert([
                'id' => (string) Str::uuid7(), 'school_id' => null, 'phase' => 'snapshot', 'attempt_id' => (string) Str::uuid7(),
            ])));
            self::fail('A null school must identify exactly the platform run.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        }
    }

    public function test_owner_reset_invalidates_a_racing_pass_even_after_its_page_checkpoint_advanced(): void
    {
        $this->load(null, []);
        $this->source->pages = [new SanctionProjectionRestartRequired('owner reset')];
        $this->source->beforeResponse = fn () => $this->scope(null, function (): void {
            $run = $this->progress(null);
            $run->forceFill(['pages' => $run->pages + 1, 'phase' => 'complete'])->save();
        });
        $this->assertRejected(fn () => $this->advance(null));
        self::assertSame('complete', $this->progress(null)->phase);
        self::assertNull(DB::table('idt_sanction_projection_source')->where('id', 1)->value('epoch'));
    }

    public function test_membership_failure_rolls_back_inbox_revision_and_restore_provenance(): void
    {
        [$school, $user] = $this->staffWorld();
        $active = $this->record($school, $user);
        $this->deliver($active);
        $terminal = array_replace($active, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $this->load($school, [$terminal]);
        $this->load(null, []);
        $before = $this->staff($school, $user);
        $failing = new class implements PlatformBanStaffMembership
        {
            public function deactivateAllForUser(string $userId): void {}

            public function deactivateForSchool(string $userId, string $schoolId): void {}

            public function restoreAllForUser(string $userId): int
            {
                throw new RuntimeException('effect failed');
            }

            public function restoreForSchool(string $userId, string $schoolId): int
            {
                throw new RuntimeException('effect failed');
            }
        };
        $event = $this->event($terminal);
        $consumer = new SanctionEventsConsumer(new InboxDeduplicator, $failing, app(TenantContext::class));
        $this->assertRejected(fn () => $this->scope($school, fn () => $consumer->handle($event)));
        self::assertSame($before, $this->staff($school, $user));
        self::assertSame(1, $this->inboxCount());
        self::assertSame(1, $this->scope($school, fn () => StaffSanction::query()->findOrFail($active['sanction_id'])->sanction_revision));
        self::assertSame('restored', $this->scope($school, fn () => app(SanctionEventsConsumer::class)->handle($event)));
    }

    public function test_reconciliation_applies_legacy_active_grounds_and_resumes_without_fabricated_inbox(): void
    {
        [$school, $user] = $this->staffWorld();
        [$other, $otherUser] = $this->staffWorld();
        $manualUser = (string) Str::uuid7();
        $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $manualUser,
            'is_active' => false, 'fired_at' => now()->subDay()]));
        $manual = $this->staff($school, $manualUser);
        $unrelated = $this->staff($other, $otherUser);
        $first = $this->record($school, $user);
        $second = $this->record($school, $manualUser);
        $this->load($school, [$first, $second]);
        $this->load(null, []);
        self::assertSame(['processed' => 1, 'complete' => false], $this->reconcile($school, 1));
        $after = $this->progress($school)->reconciliation_after_id;
        self::assertNotNull($after);
        DB::disconnect();
        self::assertSame(['processed' => 1, 'complete' => true], $this->reconcile($school, 1));
        self::assertNotSame($after, $this->progress($school)->reconciliation_after_id);
        self::assertFalse($this->staff($school, $user)['is_active']);
        self::assertNotNull($this->staff($school, $user)['sanction_restore_token']);
        self::assertSame($manual, $this->staff($school, $manualUser));
        self::assertSame($unrelated, $this->staff($other, $otherUser));
        $inactive = $this->staff($school, $user);
        self::assertSame(['processed' => 0, 'complete' => true], $this->reconcile($school));
        self::assertSame($inactive, $this->staff($school, $user));
        self::assertSame(0, $this->inboxCount());
        self::assertSame('unchanged', $this->deliver($first));
        self::assertSame($inactive, $this->staff($school, $user));
        self::assertSame(1, $this->inboxCount());
    }

    public function test_reconciliation_restores_owned_rows_from_terminals_and_tombstones_preserving_manual_dismissals(): void
    {
        foreach ([false, true] as $deleted) {
            [$school, $user] = $this->staffWorld();
            $manualUser = (string) Str::uuid7();
            $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $manualUser,
                'is_active' => false, 'fired_at' => now()->subDay()]));
            $manual = $this->staff($school, $manualUser);
            $active = $this->record($school, $user);
            $legacy = $this->record($school, $manualUser);
            $this->load($school, [$active, $legacy]);
            $this->load(null, []);
            $this->reconcile($school);
            self::assertNotNull($this->staff($school, $user)['sanction_restore_token']);
            $terminal = array_replace($active, ['sanction_status' => $deleted ? 'active' : 'revoked', 'sanction_revision' => 2, 'deleted' => $deleted]);
            $legacyTerminal = array_replace($legacy, ['sanction_status' => 'expired', 'sanction_revision' => 2]);
            $this->load($school, [$terminal, $legacyTerminal]);
            self::assertSame(['processed' => 2, 'complete' => true], $this->reconcile($school));
            self::assertTrue($this->staff($school, $user)['is_active']);
            self::assertNull($this->staff($school, $user)['sanction_restore_token']);
            self::assertSame($manual, $this->staff($school, $manualUser));
            $restored = $this->staff($school, $user);
            config()->set('contingent.sanction_events_enabled', true);
            self::assertSame('stale', $this->scope($school, fn () => app(SanctionEventsSubscription::class)->handle($this->event($active))));
            self::assertSame($restored, $this->staff($school, $user));
            self::assertSame(['processed' => 0, 'complete' => true], $this->reconcile($school));
            self::assertSame($restored, $this->staff($school, $user));
        }
    }

    public function test_reconciliation_rejects_incomplete_expired_and_foreign_scopes_without_effects_or_progress(): void
    {
        [$school, $user] = $this->staffWorld();
        $before = $this->staff($school, $user);
        $this->load($school, [$this->record($school, $user)]);
        $this->assertRejected(fn () => $this->reconcile($school));
        self::assertNull($this->progress($school)->reconciliation_after_id);
        $this->load(null, []);
        $this->assertRejected(fn () => $this->scope(null, fn () => app(StaffSanctionReconciliation::class)->advance($school)));
        $this->scope($school, fn () => SanctionProjectionRun::query()->whereKey($school)->update(['expires_at' => now()->subSecond()]));
        $this->assertRejected(fn () => $this->reconcile($school));
        self::assertSame($before, $this->staff($school, $user));
        self::assertNull($this->progress($school)->reconciliation_after_id);
        self::assertFalse($this->progress($school)->reconciliation_complete);
        self::assertSame(0, $this->scope($school, fn () => StaffSanction::query()->count()));
    }

    public function test_reconciliation_rolls_back_effects_and_checkpoint_on_page_failure(): void
    {
        [$school, $user] = $this->staffWorld();
        $record = $this->record($school, $user);
        $this->load($school, [$record]);
        $this->load(null, []);
        $before = $this->staff($school, $user);
        $writer = new class implements PlatformBanStaffMembership
        {
            public function deactivateAllForUser(string $userId): void {}

            public function deactivateForSchool(string $userId, string $schoolId): void
            {
                (new PlatformBanStaffMembershipWriter(sanctionEvents: true))->deactivateForSchool($userId, $schoolId);
                throw new RuntimeException('Failure after membership write.');
            }

            public function restoreAllForUser(string $userId): int
            {
                return 0;
            }

            public function restoreForSchool(string $userId, string $schoolId): int
            {
                return 0;
            }
        };
        $tenant = app(TenantContext::class);
        $service = new StaffSanctionReconciliation(new SanctionEventsConsumer(new InboxDeduplicator, $writer, $tenant), $tenant);
        $this->assertRejected(fn () => $this->scope($school, fn () => $service->advance($school)));
        self::assertSame($before, $this->staff($school, $user));
        self::assertNull($this->progress($school)->reconciliation_after_id);
        self::assertFalse($this->progress($school)->reconciliation_complete);
        self::assertSame(0, $this->scope($school, fn () => StaffSanction::query()->count()));
        self::assertSame(['processed' => 1, 'complete' => true], $this->reconcile($school));
        self::assertFalse($this->staff($school, $user)['is_active']);
    }

    public function test_reconciliation_poll_resets_progress_and_waits_for_platform_fence(): void
    {
        [$school, $user] = $this->staffWorld();
        $active = $this->record($school, $user);
        $this->load($school, [$active]);
        $this->load(null, []);
        $this->reconcile($school);
        $inactive = $this->staff($school, $user);
        $terminal = array_replace($active, ['sanction_status' => 'revoked', 'sanction_revision' => 2]);
        $this->source->pages = [$this->replay($school, [['position' => '11', 'record' => $terminal]], '11')];
        self::assertSame('complete', $this->advance($school));
        self::assertNull($this->progress($school)->reconciliation_after_id);
        self::assertFalse($this->progress($school)->reconciliation_complete);
        $this->assertRejected(fn () => $this->reconcile($school));
        self::assertSame($inactive, $this->staff($school, $user));
        $this->source->pages = [$this->replay(null, [], '11')];
        self::assertSame('complete', $this->advance(null));
        self::assertSame(['processed' => 1, 'complete' => true], $this->reconcile($school));
        self::assertTrue($this->staff($school, $user)['is_active']);
        self::assertSame(0, $this->inboxCount());
    }

    public function test_reconciliation_command_requires_opt_in_and_restores_the_callers_tenant(): void
    {
        [$school, $user] = $this->staffWorld();
        $this->load($school, [$this->record($school, $user)]);
        $this->load(null, []);
        $this->scope(null, function () use ($school, $user): void {
            self::assertSame(1, Artisan::call('contingent:staff-sanction-reconcile', ['--school' => $school]));
            self::assertTrue($this->staff($school, $user)['is_active']);
            foreach ([[], ['--school' => $school, '--platform' => true], ['--school' => $school, '--page-size' => '501']] as $options) {
                self::assertSame(2, Artisan::call('contingent:staff-sanction-reconcile', $options));
            }
            config()->set('contingent.sanction_events_enabled', true);
            self::assertSame(0, Artisan::call('contingent:staff-sanction-reconcile', ['--school' => $school, '--page-size' => '1']));
            self::assertStringContainsString('processed=1 complete=true', Artisan::output());
            self::assertEquals(TenantKey::platform(), app(TenantContext::class)->key());
            self::assertFalse($this->staff($school, $user)['is_active']);
        });
    }

    public function test_reconciliation_preserves_overlapping_grounds_and_later_manual_dismissal(): void
    {
        [$school, $user] = $this->staffWorld();
        $first = $this->record($school, $user);
        $second = $this->record($school, $user);
        $this->load($school, [$first, $second]);
        $this->load(null, []);
        $this->reconcile($school);
        $inactive = $this->staff($school, $user);
        $this->load($school, [array_replace($first, ['sanction_status' => 'revoked', 'sanction_revision' => 2]), $second]);
        $this->reconcile($school);
        self::assertSame($inactive, $this->staff($school, $user));
        // An explicit same-state personnel action invalidates restoration provenance.
        $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $user)->update(['is_active' => false]));
        $dismissed = $this->staff($school, $user);
        self::assertNull($dismissed['sanction_restore_token']);
        $this->load($school, [array_replace($first, ['sanction_status' => 'revoked', 'sanction_revision' => 2]),
            array_replace($second, ['sanction_status' => 'expired', 'sanction_revision' => 2])]);
        $this->reconcile($school);
        self::assertSame($dismissed, $this->staff($school, $user));
    }

    public function test_reconciliation_platform_facts_apply_across_schools_without_claiming_manual_bans(): void
    {
        [$school, $user] = $this->staffWorld();
        $other = School::factory()->create()->id;
        $manualSchool = School::factory()->create()->id;
        $this->scope($other, fn () => SchoolStaff::factory()->create(['school_id' => $other, 'user_id' => $user]));
        $this->scope($manualSchool, fn () => SchoolStaff::factory()->create(['school_id' => $manualSchool, 'user_id' => $user,
            'is_active' => false, 'fired_at' => now()->subDay()]));
        $manual = $this->staff($manualSchool, $user);
        $active = $this->record(null, $user);
        $this->load(null, [$active]);
        self::assertSame(['processed' => 1, 'complete' => true], $this->reconcile(null));
        self::assertFalse($this->staff($school, $user)['is_active']);
        self::assertFalse($this->staff($other, $user)['is_active']);
        self::assertSame($manual, $this->staff($manualSchool, $user));
        $this->load(null, [array_replace($active, ['sanction_status' => 'expired', 'sanction_revision' => 2])]);
        $this->reconcile(null);
        self::assertTrue($this->staff($school, $user)['is_active']);
        self::assertTrue($this->staff($other, $user)['is_active']);
        self::assertSame($manual, $this->staff($manualSchool, $user));
        self::assertSame(0, $this->inboxCount());
    }

    public function test_reconciliation_tombstone_invariants_reject_live_pending_and_same_revision_resurrection(): void
    {
        [$school, $user] = $this->staffWorld();
        $active = $this->record($school, $user);
        $this->load($school, [$active]);
        $this->load(null, []);
        $this->reconcile($school);
        $deleted = array_replace($active, ['deleted' => true, 'sanction_revision' => 2]);
        $this->load($school, [$deleted]);
        $this->reconcile($school);
        self::assertTrue($this->scope($school, fn () => StaffSanction::query()->findOrFail($active['sanction_id'])->deleted));
        $restored = $this->staff($school, $user);
        $this->assertRejected(fn () => $this->deliver(array_replace($active, ['sanction_revision' => 2])));
        self::assertSame(0, $this->inboxCount());
        self::assertSame($restored, $this->staff($school, $user));
        try {
            $this->scope($school, fn () => StaffSanction::query()->whereKey($active['sanction_id'])
                ->update(['deleted' => false, 'restoration_pending' => true]));
            self::fail('A live active ground cannot carry pending restoration.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        }
        $this->assertRejected(fn () => $this->load($school, [array_replace($deleted, ['deleted' => false])]));
        self::assertSame($restored, $this->staff($school, $user));
    }

    private function reconcile(?string $school, int $size = 100): array
    {
        return $this->scope($school, fn () => app(StaffSanctionReconciliation::class)->advance($school, $size));
    }

    private function bootstrap(): SanctionProjectionBootstrap
    {
        return new SanctionProjectionBootstrap($this->source, app(TenantContext::class));
    }

    private function scope(?string $school, callable $call): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $call);
    }

    private function advance(?string $school, int $size = 100): string
    {
        return $this->scope($school, fn () => $this->bootstrap()->advance($school, $size));
    }

    private function progress(?string $school): SanctionProjectionRun
    {
        return $this->scope($school, fn () => SanctionProjectionRun::query()->findOrFail($school ?? 'platform'));
    }

    private function load(?string $school, array $records, string $head = '10'): void
    {
        $this->generations[$school ?? 'platform'] = (string) Str::uuid7();
        usort($records, fn ($a, $b) => strcmp($a['sanction_id'], $b['sanction_id']));
        $this->source->pages = [$this->snapshot($school, $records), $this->replay($school, [], $head)];
        $this->scope($school, fn () => $this->bootstrap()->restart($school));
        self::assertSame('replay', $this->advance($school));
        self::assertSame('complete', $this->advance($school));
    }

    private function record(?string $school, ?string $user = null): array
    {
        return ['sanction_id' => (string) Str::uuid7(), 'user_id' => $user ?? (string) Str::uuid7(),
            'school_id' => $school, 'scope' => $school === null ? 'platform' : 'school',
            'kind' => $school === null ? 'platform_ban' : 'teaching_suspension', 'sanction_status' => 'active', 'sanction_revision' => 1, 'deleted' => false];
    }

    private function metadata(?string $school): array
    {
        return ['snapshot_id' => $this->generations[$school ?? 'platform'] ?? $this->generation, 'source_epoch' => $this->epoch,
            'covered_scope' => ['type' => $school === null ? 'platform' : 'school', 'id' => $school],
            'snapshot_watermark' => '10', 'expires_at' => $this->expires];
    }

    private function snapshot(?string $school, array $records, bool $complete = true): array
    {
        return $this->metadata($school) + ['watermark' => '10', 'records' => $records, 'complete' => $complete,
            'continuation' => $complete ? null : 'snapshot-next', 'replay_cursor' => 'replay-start'];
    }

    private function replay(?string $school, array $changes, string $head, bool $complete = true): array
    {
        return $this->metadata($school) + ['watermark' => $head, 'changes' => $changes, 'complete' => $complete,
            'cursor' => $complete ? 'replay-done' : 'replay-next'];
    }

    private function staffWorld(): array
    {
        $school = School::factory()->create()->id;
        $user = (string) Str::uuid7();
        $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $user]));

        return [$school, $user];
    }

    private function staff(string $school, string $user): array
    {
        return $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $user)->firstOrFail()->getAttributes());
    }

    private function event(array $record): EventEnvelopeData
    {
        unset($record['deleted']);
        $status = $record['sanction_status'];

        return new EventEnvelopeData(eventId: (string) Str::uuid7(), name: 'moderation.sanction.'.match ($status) {
            'active' => 'issued', 'expired' => 'expired', default => 'revoked',
        }, schemaVersion: $status === 'active' ? 2 : 1, occurredAt: new DateTimeImmutable, schoolId: $record['school_id'],
            actor: ['type' => 'system', 'id' => null], payload: $record);
    }

    private function deliver(array $record): string
    {
        $event = $this->event($record);

        // Stable delivery ID makes duplicate checks meaningful across fresh consumer instances.
        $key = json_encode($record, JSON_THROW_ON_ERROR);
        $this->events[$key] ??= $event;

        return $this->scope($record['school_id'], fn () => app(SanctionEventsConsumer::class)->handle($this->events[$key]));
    }

    private function inboxCount(): int
    {
        return DB::table('carrier_inbox')->where('consumer_key', SanctionEventsConsumer::CONSUMER_KEY)->count();
    }

    private function assertIncomplete(array $record): void
    {
        try {
            $this->deliver($record);
            self::fail('Incomplete scoped proof must leave the terminal retryable.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('projection is incomplete', $error->getMessage());
        }
    }

    private function assertRejected(callable $call): void
    {
        try {
            $call();
            self::fail('Invalid projection progress must fail closed.');
        } catch (LogicException|RuntimeException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}

final class ScriptedSanctionProjectionSource implements SanctionProjectionSource
{
    public array $pages = [];

    public array $calls = [];

    public ?\Closure $beforeResponse = null;

    public function snapshot(?string $schoolId, ?string $continuation, int $pageSize): array
    {
        return $this->next(['snapshot', $schoolId, $continuation, $pageSize]);
    }

    public function changes(?string $schoolId, string $cursor, int $pageSize): array
    {
        return $this->next(['changes', $schoolId, $cursor, $pageSize]);
    }

    private function next(array $call): array
    {
        Assert::assertSame(0, DB::transactionLevel(), 'Owner HTTP must run outside SQL transactions.');
        $this->calls[] = $call;
        ($this->beforeResponse ?? static fn () => null)();
        $page = array_shift($this->pages);
        if ($page instanceof \Throwable) {
            throw $page;
        }

        return $page;
    }
}
