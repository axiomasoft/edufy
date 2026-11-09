<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\PersonalData;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Profile\ConsentExclusionReview;
use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Models\PrivacyReviewResolution;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\NativePrivacyFacts;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

/** Local successors of the frozen personal-data tests; external owner obligations remain in their ledger rows. */
final class NativePersonalDataReviewTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $originalBase;

    private string $schoolA;

    private string $schoolB;

    private string $student = '01920000-0000-7000-8000-0000000000b1';

    private string $reviewer = '01920000-0000-7000-8000-0000000000b2';

    private string $platformReviewer = '01920000-0000-7000-8000-0000000000b3';

    private string $discipline;

    private NativePrivacyFacts $facts;

    private InteractiveWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        AiPolicy::forPlatform();
        $this->schoolA = SchoolRef::create()->id;
        $this->schoolB = SchoolRef::create()->id;
        $this->discipline = (string) Str::uuid7();
        $this->world = InteractiveWorld::bind();
        $this->facts = new NativePrivacyFacts([$this->schoolA, $this->schoolB]);
        $this->facts->roles = [$this->schoolA.'|'.$this->reviewer => 'director', 'platform|'.$this->platformReviewer => 'platform_moderator'];
        $this->facts->bind();
        $this->originalBase = base_path();
        app()->setBasePath(NativePrivacyFacts::localCatalog());
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        OwnerRuntimeFixture::restore();
        app(TenantContext::class)->clear();
        app()->setBasePath($this->originalBase);
        parent::tearDown();
    }

    public function test_production_review_and_erasure_capabilities_remain_unavailable(): void
    {
        app()->setBasePath($this->originalBase);
        foreach (NativePrivacyFacts::LOCAL_CAPABILITIES as $capability) {
            self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['available']);
            try {
                ServiceCatalog::requireCapability($capability, 'ai');
                self::fail('Component fixture enabled a production capability.');
            } catch (CapabilityUnavailable $exception) {
                self::assertStringContainsString($capability, $exception->getMessage());
            }
        }
    }

    public function test_revocation_blocks_new_profile_rows_but_preserves_existing_rows(): void
    {
        $this->scope(null, function (): void {
            $this->current(null, true);
            $existing = $this->write(null, 'fractions');
            $this->current(null, false);
            $this->rejected(fn () => $this->write(null, 'decimals'));
            self::assertTrue(KnowledgeMapEntry::query()->whereKey($existing->id)->exists());
            self::assertSame(1, KnowledgeMapEntry::query()->where('student_id', $this->student)->count());
        });
    }

    public function test_cross_school_aggregate_exposes_only_original_person_totals(): void
    {
        $this->scope($this->schoolA, fn () => KnowledgeMapEntry::factory()->create([
            'student_id' => $this->student, 'source_school_id' => $this->schoolA, 'discipline_id' => $this->discipline,
            'topic' => 'algebra', 'mastery' => 0.8, 'sessions_count' => 3, 'error_count' => 1,
        ]));
        $this->scope($this->schoolB, fn () => KnowledgeMapEntry::factory()->create([
            'student_id' => $this->student, 'source_school_id' => $this->schoolB, 'discipline_id' => (string) Str::uuid7(),
            'topic' => 'geometry', 'mastery' => 0.6, 'sessions_count' => 2, 'error_count' => 0,
        ]));
        $this->scope(null, function (): void {
            $aggregate = app(ReadKnowledgeAggregate::class)->forStudent($this->student);
            self::assertInstanceOf(KnowledgeAggregate::class, $aggregate);
            self::assertSame(2, $aggregate->topicCount);
            self::assertSame(2, $aggregate->disciplineCount);
            self::assertSame(5, $aggregate->totalSessions);
            self::assertSame(1, $aggregate->totalErrors);
            self::assertSame(0.7, $aggregate->averageMastery);
            $reflection = new \ReflectionClass(ReadKnowledgeAggregate::class);
            self::assertTrue($reflection->hasMethod('forStudent'));
            foreach ($reflection->getMethods() as $method) {
                self::assertStringNotContainsString('topic', $method->getName());
            }
            self::assertArrayNotHasKey('topics', get_object_vars($aggregate));
        });
    }

    public function test_scoped_episodes_regrant_and_per_target_exclusion_preserve_history(): void
    {
        $this->scope(null, function (): void {
            $this->current($this->schoolA, true);
            $this->current($this->schoolB, true);
            $a = $this->write($this->schoolA, 'fractions');
            $b = $this->write($this->schoolB, 'fractions');
            self::assertNotSame($a->id, $b->id);
            $episode = $this->revokeFact($this->schoolA);
            $this->travel(73)->hours();
            $this->rejected(fn () => $this->write($this->schoolA, 'blocked'));
            $this->write($this->schoolB, 'allowed');
            self::assertSame(3, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
            $this->scope($this->schoolA, function () use ($a, $episode): void {
                $review = app(ConsentExclusionReview::class);
                self::assertCount(1, $review->pending($this->student, $this->reviewer));
                self::assertSame([$episode], array_column($review->pending($this->student, $this->reviewer), 'episode_id'));
                self::assertCount(1, $review->queue($this->reviewer));
                self::assertCount(1, $review->queue($this->reviewer, overdueOnly: true));
                self::assertCount(1, $review->overdue($this->student, $this->reviewer));
                $resolution = $review->resolve($this->student, $episode, 'knowledge', $a->id, $this->reviewer, 'exclude', 'Revoked', $this->schoolA);
                self::assertSame($resolution->id, $review->resolve($this->student, $episode, 'knowledge', $a->id, $this->reviewer, 'exclude', 'Revoked', $this->schoolA)->id);
                self::assertSame([], $review->overdue($this->student, $this->reviewer));
            });
            self::assertSame(2, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
            self::assertTrue(KnowledgeMapEntry::query()->whereKey($a->id)->exists());
            $this->current($this->schoolA, true);
            $this->write($this->schoolA, 'new episode');
            $next = $this->revokeFact($this->schoolA);
            self::assertNotSame($episode, $next);
            $this->scope($this->schoolA, function () use ($next): void {
                $rows = app(ConsentExclusionReview::class)->pending($this->student, $this->reviewer);
                self::assertCount(2, $rows);
                self::assertSame([$next], array_values(array_unique(array_column($rows, 'episode_id'))));
            });
            $this->revokeFact(null);
            $this->rejected(fn () => $this->write($this->schoolB, 'platform blocked'));
            foreach ([AiRecommendation::class, AiLessonSummary::class] as $model) {
                $this->rejected(fn () => $this->scope($this->schoolB, fn () => $model::query()->create(['student_id' => $this->student, 'school_id' => $this->schoolB])));
            }
            $this->expectException(AuthorizationException::class);
            $this->scope($this->schoolB, fn () => app(ConsentExclusionReview::class)->pending($this->student, $this->reviewer));
        });
    }

    public function test_human_tombstones_all_personal_artifacts_and_erasure_retains_crisis_and_skeletons(): void
    {
        $this->scope(null, function (): void {
            $this->seed(AiAgentsSeeder::class);
            app(EnsureTaskPartitions::class)->execute();
            $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student]);
            $crisis = AiCrisisEvent::factory()->create(['student_id' => $this->student]);
            [$task, $recommendation, $summary] = $this->scope($this->schoolA, function (): array {
                $task = AiTask::factory()->create(['agent_id' => AiAgent::query()->where('code', 'homework_check')->sole()->id, 'school_id' => $this->schoolA, 'student_id' => $this->student]);

                return [$task, AiRecommendation::factory()->create(['student_id' => $this->student, 'school_id' => $this->schoolA, 'ai_task_id' => $task->id]),
                    AiLessonSummary::factory()->create(['student_id' => $this->student, 'school_id' => $this->schoolA, 'ai_task_id' => $task->id])];
            });
            $payload = AiTaskPayload::factory()->create(['student_id' => $this->student, 'ai_task_id' => $task->id, 'input' => ['answer' => 'private']]);
            $request = $this->requestFact();
            $review = app(ConsentExclusionReview::class);
            self::assertCount(3, $review->pending($this->student, $this->platformReviewer));
            try {
                app(AiErasureHandler::class)->erase($this->student);
                self::fail('Automatic erasure skipped human review.');
            } catch (\LogicException $exception) {
                self::assertStringContainsString('human tombstone review', $exception->getMessage());
                self::assertNull($entry->refresh()->tombstoned_at);
            }
            $this->travel(73)->hours();
            self::assertCount(3, $review->overdue($this->student, $this->platformReviewer));
            foreach ($review->pending($this->student, $this->platformReviewer) as $target) {
                $review->resolve($this->student, $request, $target['target_type'], $target['target_id'], $this->platformReviewer, 'tombstone', 'Approved erasure', $target['school_id']);
            }
            self::assertSame([], $review->overdue($this->student, $this->platformReviewer));
            $report = app(AiErasureHandler::class)->erase($this->student);
            self::assertNotNull($entry->refresh()->tombstoned_at);
            self::assertSame(0.0, $entry->mastery);
            self::assertSame(0, $entry->sessions_count);
            self::assertSame(0, $entry->error_count);
            self::assertSame('erased:'.$entry->id, $entry->topic);
            self::assertSame(0, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
            $this->scope($this->schoolA, function () use ($recommendation, $summary, $task): void {
                self::assertNotNull($recommendation->refresh()->tombstoned_at);
                self::assertSame('', $recommendation->body);
                self::assertSame('', $recommendation->title);
                self::assertNotNull($summary->refresh()->tombstoned_at);
                self::assertSame('', $summary->summary);
                self::assertTrue(AiTask::query()->whereKey($task->id)->exists());
            });
            self::assertTrue(AiCrisisEvent::query()->whereKey($crisis->id)->exists());
            self::assertGreaterThanOrEqual(1, $report->counts['crisis_events_retained']);
            self::assertStringContainsString('кризис', $report->retentionBasis);
            self::assertSame(3, $report->counts['personal_artifacts_retained']);
            self::assertNull($payload->refresh()->student_id);
            self::assertEmpty($payload->input);
            self::assertEmpty($payload->output);
        });
    }

    public function test_lawful_hold_excludes_content_and_sql_resolutions_are_append_only(): void
    {
        $this->scope(null, function (): void {
            $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student, 'topic' => 'lawful evidence', 'mastery' => 0.75]);
            $this->facts->holds[KnowledgeMapEntry::class.'|'.$entry->id] = 'active-investigation';
            $request = $this->requestFact();
            $review = app(ConsentExclusionReview::class);
            $resolution = $review->resolve($this->student, $request, 'knowledge', $entry->id, $this->platformReviewer, 'tombstone', 'Preserve lawful hold', null);
            self::assertSame('lawful evidence', $entry->refresh()->topic);
            self::assertSame(0.75, $entry->mastery);
            self::assertTrue($entry->excluded_from_aggregate);
            self::assertNull($entry->tombstoned_at);
            self::assertSame(0, app(ReadKnowledgeAggregate::class)->forStudent($this->student)->topicCount);
            self::assertSame([], $review->pending($this->student, $this->platformReviewer));
            foreach (['update', 'delete'] as $operation) {
                try {
                    DB::transaction(function () use ($resolution, $operation): void {
                        $query = PrivacyReviewResolution::query()->whereKey($resolution->id);
                        $operation === 'update' ? $query->update(['reason' => 'rewritten']) : $query->delete();
                    });
                    self::fail('Immutable human decision mutated.');
                } catch (QueryException $exception) {
                    self::assertSame('P0001', $exception->errorInfo[0]);
                    self::assertStringContainsString('append-only', $exception->getMessage());
                }
            }
            self::assertSame('Preserve lawful hold', $resolution->refresh()->reason);
            self::assertSame(1, app(AiErasureHandler::class)->erase($this->student)->counts['personal_artifacts_retained']);
        });
    }

    public function test_current_authority_denies_pending_queue_and_resolution_without_mutating_rows(): void
    {
        $this->scope(null, function (): void {
            $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student]);
            $episode = $this->revokeFact(null);
            $review = app(ConsentExclusionReview::class);
            self::assertCount(1, $review->pending($this->student, $this->platformReviewer));
            unset($this->facts->roles['platform|'.$this->platformReviewer]);
            foreach ([fn () => $review->pending($this->student, $this->platformReviewer), fn () => $review->queue($this->platformReviewer),
                fn () => $review->resolve($this->student, $episode, 'knowledge', $entry->id, $this->platformReviewer, 'exclude', 'Revoked', null)] as $operation) {
                try {
                    $operation();
                    self::fail('A prior owner grant authorized the next call.');
                } catch (AuthorizationException) {
                    self::assertFalse($entry->refresh()->excluded_from_aggregate);
                    self::assertSame(0, PrivacyReviewResolution::query()->count());
                }
            }
        });
    }

    public function test_two_runtime_processes_serialize_resolution_and_leave_the_next_episode_pending(): void
    {
        $this->scope(null, function (): void {
            $entry = KnowledgeMapEntry::factory()->create(['student_id' => $this->student]);
            $episode = $this->revokeFact(null);
            OwnerRuntimeFixture::connect();
            self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
            DB::beginTransaction();
            app(ConsentExclusionReview::class)->resolve($this->student, $episode, 'knowledge', $entry->id, $this->platformReviewer, 'exclude', 'Revoked', null);
            $this->current(null, true);
            $next = $this->revokeFact(null);
            $script = <<<'WORKER'
require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
\Edufy\Testing\ServiceWorker::boot(['AiCore\\Tests\\' => $argv[1].'/modules/ai/AiCore/tests']);
\Edufy\Testing\OwnerRuntimeFixture::connect();
if (\Illuminate\Support\Facades\DB::selectOne('SELECT session_user AS login')->login !== 'ai_runtime') { throw new \RuntimeException('Worker is not runtime LOGIN.'); }
$facts = new \AiCore\Tests\Support\NativePrivacyFacts;
$facts->roles['platform|'.$argv[5]] = 'platform_moderator';
$facts->episodes = array_map(fn ($r) => new \AiCore\Application\Ports\Identity\ConsentRecord(...$r), json_decode($argv[6], true, flags: JSON_THROW_ON_ERROR));
$facts->bind();
app()->setBasePath(\AiCore\Tests\Support\NativePrivacyFacts::localCatalog());
\Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', 'edufy-native-privacy-worker', false)");
app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(\Edufy\Kernel\Tenancy\TenantKey::platform(), function () use ($argv): void {
    $row = app(\AiCore\Application\Profile\ConsentExclusionReview::class)->resolve($argv[2], $argv[3], 'knowledge', $argv[4], $argv[5], 'exclude', 'Revoked', null);
    echo $row->episode_id;
});
WORKER;
            $worker = new Process([PHP_BINARY, '-r', $script, dirname($this->originalBase, 2), $this->student, $episode, $entry->id, $this->platformReviewer,
                json_encode($this->facts->episodes, JSON_THROW_ON_ERROR)], $this->originalBase, timeout: 30);
            $worker->start();
            try {
                $blocked = false;
                $deadline = microtime(true) + 15;
                do {
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    $blocked = DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'edufy-native-privacy-worker' AND wait_event_type = 'Lock') AS waiting")->waiting;
                    if ($blocked || ! $worker->isRunning()) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                self::assertTrue($blocked, $worker->getErrorOutput());
                DB::commit();
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
                self::assertSame($episode, $worker->getOutput());
                self::assertSame(1, PrivacyReviewResolution::query()->where('episode_id', $episode)->count());
                $pending = app(ConsentExclusionReview::class)->pending($this->student, $this->platformReviewer);
                self::assertCount(1, $pending);
                self::assertSame($next, $pending[0]['episode_id']);
                self::assertNotSame($episode, $next);
            } finally {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        });
    }

    private function scope(?string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $operation);
    }

    private function current(?string $school, bool $granted): ConsentRecord
    {
        return $this->world->consent($this->reviewer, $this->student, $school, 'ai_behavior_analysis', $granted);
    }

    private function revokeFact(?string $school): string
    {
        $this->travel(1)->seconds();
        $record = $this->current($school, false);
        $this->facts->episodes[] = $record;

        return $record->id;
    }

    private function requestFact(): string
    {
        $this->travel(1)->seconds();
        $id = (string) Str::uuid7();
        $this->facts->requests['platform|'.$this->student][] = ['id' => $id, 'requested_at' => now()->toAtomString()];

        return $id;
    }

    private function write(?string $school, string $topic): mixed
    {
        return $this->scope($school, fn () => app(UpdateKnowledgeMap::class)->applyRunResult($this->student, $this->discipline, new KnowledgeRunDelta($topic, null, 0.5)));
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Revocation did not prevent a new AI artifact.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('consent', $exception->errors());
        }
    }
}
