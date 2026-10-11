<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Reconcile;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * C5.1 Done: reconcile job of orphan K1 references without CASCADE (A3.1-5). Moderation keeps evidence (retention,
 * DP-08): the job reports rows whose account is no longer canonical, records one audit finding and deletes nothing.
 */
final class OrphanReferencesTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    public function test_orphan_accounts_are_reported_and_audited_without_deleting_evidence(): void
    {
        $this->installCanonicalReferenceStub();
        $school = $this->uuid();
        $kept = $this->uuid();
        $gone = $this->uuid();
        $this->inSchool($school, function () use ($gone, $kept, $school): void {
            Report::factory()->create(['school_id' => $school, 'reporter_id' => $kept]);
            Report::factory()->count(2)->create(['school_id' => $school, 'reporter_id' => $gone]);
        });

        $this->artisan('moderation:reconcile-orphans --no-record')->assertSuccessful();
        self::assertSame([], $this->inPlatform(fn (): array => app(AuditReadFeed::class)->forAction('moderation.reconcile.orphans_found')));

        $this->rejectCanonicalReferences($gone);
        $this->artisan('moderation:reconcile-orphans')
            ->expectsOutputToContain('"orphans":{"mod_reports.reporter_id":["'.$gone.'"]},"orphan_rows":2')
            ->assertSuccessful();

        $finding = $this->inPlatform(fn (): array => app(AuditReadFeed::class)->forAction('moderation.reconcile.orphans_found'));
        self::assertCount(1, $finding);
        self::assertEquals(['orphan_rows' => 2, 'columns' => ['mod_reports.reporter_id' => 1]], $finding[0]['record']->payload);
        self::assertSame(3, $this->inSchool($school, fn (): int => Report::query()->count()));
    }
}
