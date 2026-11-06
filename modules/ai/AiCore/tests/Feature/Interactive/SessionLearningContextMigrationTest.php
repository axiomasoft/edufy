<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Interactive;

use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Native schema/owner-role fixtures only. Actual actor/consent checks are in SessionLearningContextHostTest. */
final class SessionLearningContextMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (string) Str::uuid7();
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_unused_schema_round_trip_preserves_legacy_session_identity_and_state(): void
    {
        $this->scope(function (): void {
            $session = $this->sessionRow();
            $migration = $this->migration();
            $migration->down();
            self::assertFalse(Schema::hasColumn('ai_sessions', 'learning_context'));
            $migration->up();
            self::assertNull($session->refresh()->learning_context);
            self::assertSame(0, $session->learning_context_revision);
            self::assertSame('active', $session->status->value);
            self::assertSame($this->school, $session->school_id);
            self::assertSame('01920000-0000-7000-8000-0000000000b1', $session->student_id);
        });
    }

    public function test_runtime_sql_cannot_skip_revision_expand_schema_or_rebind_a_saved_context(): void
    {
        $this->scope(function (): void {
            $session = $this->sessionRow(true);
            OwnerRuntimeFixture::connect();
            self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $context = (new LearningContext(new LessonIntent('Первая цель', 'guide')))->toArray();
            $session->forceFill(['learning_context' => $context, 'learning_context_revision' => 1])->save();
            foreach ([
                ['learning_context_revision' => 2],
                ['learning_context' => array_replace($context, ['goal' => 'Changed']), 'learning_context_revision' => 3],
                ['learning_context' => $context + ['mastery' => true], 'learning_context_revision' => 2],
                ['class_id' => (string) Str::uuid7()],
                ['student_id' => '01920000-0000-7000-8000-0000000000b2'],
            ] as $change) {
                try {
                    DB::transaction(fn () => $session->fresh()->forceFill($change)->save());
                    self::fail('Native learning context invariant was bypassed.');
                } catch (QueryException $error) {
                    self::assertSame('23514', $error->errorInfo[0] ?? null);
                }
            }
            self::assertEquals($context, $session->refresh()->learning_context);
            self::assertSame(1, $session->learning_context_revision);
        });
    }

    public function test_rollback_refuses_used_and_erased_context_revisions(): void
    {
        $this->scope(function (): void {
            $session = $this->sessionRow(true);
            $session->forceFill(['learning_context' => (new LearningContext(new LessonIntent('Цель', 'guide')))->toArray(),
                'learning_context_revision' => 1])->save();
            foreach ([false, true] as $erase) {
                if ($erase) {
                    $session->forceFill(['learning_context' => null, 'learning_context_revision' => 2])->save();
                }
                try {
                    $this->migration()->down();
                    self::fail('Used learning context revision was discarded.');
                } catch (QueryException $error) {
                    self::assertSame('23514', $error->errorInfo[0] ?? null);
                }
                self::assertTrue(Schema::hasColumn('ai_sessions', 'learning_context_revision'));
            }
            self::assertSame(2, $session->refresh()->learning_context_revision);
        });
    }

    private function sessionRow(bool $selfStudy = false): AiSession
    {
        return AiSession::query()->create(['student_id' => '01920000-0000-7000-8000-0000000000b1',
            'initiated_by' => $selfStudy ? '01920000-0000-7000-8000-0000000000b1' : null,
            'school_id' => $this->school, 'status' => 'active', 'started_at' => now()]);
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function migration(): Migration
    {
        return require dirname((new \ReflectionClass(AiSession::class))->getFileName(), 5).'/database/migrations/2026_11_05_120000_add_session_learning_context.php';
    }
}
