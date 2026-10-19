<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\PersonalData;

use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use AiCore\Application\Profile\ConsentExclusionReview;
use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Models\PrivacyReviewResolution;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Tests\Feature\PrivacyReviewFixtures;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Platform\Application\Erasure\SubmitErasureRequest;
use SchoolOrg\Domain\Models\Discipline;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ConsentExclusionReviewTest extends TestCase
{
    use DatabaseMigrations, PrivacyReviewFixtures;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        // The scoped-origin unique key has no lossless legacy equivalent.
        if ($this->app !== null && Schema::hasTable('idt_knowledge_map')) {
            DB::table('idt_knowledge_map')->delete();
        }
        parent::tearDown();
    }

    public function test_school_platform_scopes_regrant_future_writes_and_per_target_exclusion(): void
    {
        $this->privacyFixtures();
        $tenant = app(TenantContext::class);
        $discipline = Discipline::factory()->create()->id;
        $write = fn (string $school, string $topic) => $tenant->runFor(new TenantKey('school', $school), fn () => app(UpdateKnowledgeMap::class)->applyRunResult($this->student, $discipline, new KnowledgeRunDelta(topic: $topic, subtopic: null, mastery: 0.5)));
        $this->consent('ai_behavior_analysis', $this->schoolA, true);
        $this->consent('ai_behavior_analysis', $this->schoolB, true);
        $a = $write($this->schoolA, 'fractions');
        $b = $write($this->schoolB, 'fractions');
        self::assertNotSame($a->id, $b->id);
        $episode = $this->consent('ai_behavior_analysis', $this->schoolA);
        $this->consent('ai_behavior_analysis', $this->schoolA);
        $this->travel(73)->hours();
        $this->rejected(fn () => $write($this->schoolA, 'blocked'));
        $write($this->schoolB, 'allowed');
        self::assertSame(3, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
        $tenant->runFor(new TenantKey('school', $this->schoolA), function () use ($a, $episode): void {
            $review = app(ConsentExclusionReview::class);
            self::assertCount(1, $review->pending($this->student, $this->reviewer));
            self::assertCount(1, $review->queue($this->reviewer));
            self::assertCount(1, $review->queue($this->reviewer, overdueOnly: true));
            self::assertCount(1, $review->overdue($this->student, $this->reviewer));
            $resolution = $review->resolve($this->student, $episode, 'knowledge', $a->id, $this->reviewer, 'exclude', 'Revoked', $this->schoolA);
            self::assertSame($resolution->id, $review->resolve($this->student, $episode, 'knowledge', $a->id, $this->reviewer, 'exclude', 'Revoked', $this->schoolA)->id);
            self::assertSame([], $review->overdue($this->student, $this->reviewer));
        });
        self::assertSame(2, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
        self::assertTrue(KnowledgeMapEntry::query()->whereKey($a->id)->exists());
        $this->consent('ai_behavior_analysis', $this->schoolA, true);
        $write($this->schoolA, 'new episode');
        $newEpisode = $this->consent('ai_behavior_analysis', $this->schoolA);
        $tenant->runFor(new TenantKey('school', $this->schoolA), function () use ($newEpisode): void {
            $rows = app(ConsentExclusionReview::class)->pending($this->student, $this->reviewer);
            self::assertCount(2, $rows);
            self::assertSame([$newEpisode], array_values(array_unique(array_column($rows, 'episode_id'))));
        });
        $this->consent('ai_behavior_analysis', null);
        $this->rejected(fn () => $write($this->schoolB, 'platform blocked'));
        config(['ai.summary_publication' => true]);
        foreach ([AiRecommendation::class, AiLessonSummary::class] as $model) {
            $this->rejected(fn () => $tenant->runFor(new TenantKey('school', $this->schoolB), fn () => $model::query()->create([
                'student_id' => $this->student, 'school_id' => $this->schoolB,
            ])));
        }
        $this->expectException(AuthorizationException::class);
        $tenant->runFor(new TenantKey('school', $this->schoolB), fn () => app(ConsentExclusionReview::class)->pending($this->student, $this->reviewer));
    }

    public function test_erasure_requires_human_tombstone_preserves_skeleton_and_lawful_crisis_archive(): void
    {
        $this->privacyFixtures();
        $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student]);
        $crisis = AiCrisisEvent::factory()->create(['student_id' => $this->student]);
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), function () use ($entry, $crisis): void {
            $request = app(SubmitErasureRequest::class)->execute($this->student, $this->parent);
            $review = app(ConsentExclusionReview::class);
            self::assertCount(1, $review->pending($this->student, $this->platformReviewer));
            try {
                app(AiErasureHandler::class)->erase($this->student);
                self::fail('Automatic erasure skipped human review');
            } catch (\LogicException) {
                self::assertNull($entry->refresh()->tombstoned_at);
            }
            $this->travel(73)->hours();
            self::assertCount(1, $review->overdue($this->student, $this->platformReviewer));
            $review->resolve($this->student, $request->id, 'knowledge', $entry->id, $this->platformReviewer, 'tombstone', 'Approved erasure', null);
            self::assertSame([], $review->overdue($this->student, $this->platformReviewer));
            app(AiErasureHandler::class)->erase($this->student);
            self::assertNotNull($entry->refresh()->tombstoned_at);
            self::assertSame(0.0, $entry->refresh()->mastery);
            self::assertSame(0, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
            self::assertTrue(AiCrisisEvent::query()->whereKey($crisis->id)->exists());
        });
    }

    public function test_lawful_hold_preserves_content_but_excludes_it_and_resolutions_are_append_only(): void
    {
        $this->privacyFixtures();
        $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student, 'topic' => 'lawful evidence', 'mastery' => 0.75]);
        $holds = \Mockery::mock(RetentionHoldFacts::class);
        $holds->shouldReceive('skipReason')->with(KnowledgeMapEntry::class, $entry->id)->andReturn('active-investigation');
        $this->app->instance(RetentionHoldFacts::class, $holds);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($entry): void {
            $request = app(SubmitErasureRequest::class)->execute($this->student, $this->parent);
            $review = app(ConsentExclusionReview::class);
            $resolution = $review->resolve($this->student, $request->id, 'knowledge', $entry->id,
                $this->platformReviewer, 'tombstone', 'Preserve lawful hold', null);
            self::assertSame('lawful evidence', $entry->refresh()->topic);
            self::assertSame(0.75, $entry->mastery);
            self::assertTrue($entry->excluded_from_aggregate);
            self::assertNull($entry->tombstoned_at);
            self::assertSame([], $review->pending($this->student, $this->platformReviewer));
            foreach (['update', 'delete'] as $operation) {
                try {
                    DB::transaction(function () use ($resolution, $operation): void {
                        $query = PrivacyReviewResolution::query()->whereKey($resolution->id);
                        if ($operation === 'update') {
                            $query->update(['reason' => 'rewritten']);
                        } else {
                            $query->delete();
                        }
                    });
                    self::fail('Immutable human decision mutated');
                } catch (QueryException $exception) {
                    self::assertStringContainsString('append-only', $exception->getMessage());
                }
            }
            self::assertSame(1, app(AiErasureHandler::class)->erase($this->student)->counts['personal_artifacts_retained']);
        });
    }

    public function test_two_connections_serialize_revoke_and_resolution_without_reusing_prior_episode(): void
    {
        $this->privacyFixtures();
        $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student]);
        $episode = $this->consent('ai_behavior_analysis', null);
        $tenant = app(TenantContext::class);
        DB::beginTransaction();
        $tenant->runFor(TenantKey::platform(), fn () => app(ConsentExclusionReview::class)->resolve($this->student, $episode, 'knowledge', $entry->id,
            $this->platformReviewer, 'exclude', 'Revoked', null));
        $this->consent('ai_behavior_analysis', null, true);
        $next = $this->consent('ai_behavior_analysis', null);
        $script = <<<'WORKER'
require 'tests/Support/TestResourceGuard.php';
\Tests\Support\TestResourceGuard::configure();
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Tests\Support\TestResourceGuard::assertSafe($app);
$app->instance(\AiCore\Application\Ports\Identity\PrivacyReviewAuthority::class, new class implements \AiCore\Application\Ports\Identity\PrivacyReviewAuthority {
    public function authorize(string $actorId, bool $platformOnly = false): string { return 'platform_moderator'; }
});
\Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', 'edufy-p57-review-worker', false)");
app(\Edufy\Kernel\Tenancy\TenantContext::class)->runPlatform(function () use ($argv): void {
    $row = app(\AiCore\Application\Profile\ConsentExclusionReview::class)->resolve($argv[1], $argv[2], 'knowledge', $argv[3], $argv[4], 'exclude', 'Revoked', null);
    echo $row->episode_id;
});
WORKER;
        $worker = new Process([PHP_BINARY, '-r', $script, $this->student, $episode, $entry->id, $this->platformReviewer], base_path(), timeout: 20);
        $worker->start();
        try {
            $deadline = microtime(true) + 10;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                /** @var object{waiting: bool} $waiting */
                $waiting = DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'edufy-p57-review-worker' AND wait_event_type = 'Lock') AS waiting");
                $blocked = $waiting->waiting;
                if ($blocked || ! $worker->isRunning()) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertTrue($blocked, $worker->getErrorOutput());
            DB::commit();
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertSame($episode, $worker->getOutput());
            $pending = $tenant->runFor(TenantKey::platform(), fn () => app(ConsentExclusionReview::class)->pending($this->student, $this->platformReviewer));
            self::assertCount(1, $pending);
            self::assertSame($next, $pending[0]['episode_id']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Revocation did not prevent new AI artifact');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('consent', $exception->errors());
        }
    }
}
