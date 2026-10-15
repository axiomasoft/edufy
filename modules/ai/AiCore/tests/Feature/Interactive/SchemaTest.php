<?php

declare(strict_types=1);

use AiCore\Contracts\AgentRegistry;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

describe('AiCoreInteractiveSchema', function (): void {
    it('rolls back interactive migrations without orphan foreign keys', function (): void {
        $paths = [
            dirname(__DIR__, 3).'/database/migrations/2026_09_21_170040_seed_interactive_settings.php',
            dirname(__DIR__, 3).'/database/migrations/2026_09_21_170030_add_ai_session_fk_to_ai_crisis_events_table.php',
            dirname(__DIR__, 3).'/database/migrations/2026_09_21_170020_create_ai_vlm_results_table.php',
            dirname(__DIR__, 3).'/database/migrations/2026_09_21_170010_create_ai_sessions_table.php',
        ];

        foreach ($paths as $path) {
            expect(Artisan::call('migrate:rollback', ['--path' => $path, '--realpath' => true, '--force' => true]))->toBe(0);
        }

        expect(Schema::hasTable('ai_sessions'))->toBeFalse()
            ->and(Schema::hasTable('ai_vlm_results'))->toBeFalse()
            ->and(Schema::hasColumn('ai_crisis_events', 'ai_session_id'))->toBeFalse();

        foreach (array_reverse($paths) as $path) {
            expect(Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]))->toBe(0);
        }

        expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0);
    });

    it('rejects invalid realtime_media_mode values', function (): void {
        expect(DB::table('pg_constraint')->where('conname', 'ai_sessions_realtime_media_mode_domain')->exists())->toBeTrue();

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $student = User::factory()->create();
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => null,
                'status' => AiSessionStatus::Active,
                'realtime_media_mode' => RealtimeMediaMode::LibraryAssist,
                'started_at' => now(),
            ]);

            $thrown = null;
            try {
                $session->forceFill(['realtime_media_mode' => 'foo']);
                $session->save();
            } catch (Throwable $exception) {
                $thrown = $exception;
            }

            expect($thrown)->not->toBeNull('invalid realtime_media_mode must be rejected');
            expect(in_array($thrown::class, [QueryException::class, ValueError::class], true))->toBeTrue();
        });
    });

    it('keeps ai_vlm_results columns canonical without binary image storage', function (): void {
        $expected = [
            'id',
            'ai_session_id',
            'triggered_at',
            'trigger_type',
            'image_hash',
            'recognized_text',
            'current_step',
            'progress_percent',
            'errors',
            'hint_type',
            'pedagogy_tag',
            'vlm_confidence',
            'vlm_latency_ms',
            'raw_response',
            'created_at',
        ];

        $actual = Schema::getColumnListing('ai_vlm_results');
        sort($expected);
        sort($actual);

        expect($actual)->toBe($expected);

        $binaryColumns = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('table_name', 'ai_vlm_results')
            ->whereIn('data_type', ['bytea', 'binary'])
            ->count();

        expect($binaryColumns)->toBe(0);
    });

    it('seeds tutor_realtime_media from the registry idempotently', function (): void {
        $this->seed(AiAgentsSeeder::class);
        $first = DB::table('ai_agents')->where('code', 'tutor_realtime_media')->first();
        expect($first)->not->toBeNull();

        $this->seed(AiAgentsSeeder::class);
        expect(DB::table('ai_agents')->where('code', 'tutor_realtime_media')->count())->toBe(1)
            ->and(collect(app(AgentRegistry::class)->all())->pluck('code'))->toContain('tutor_realtime_media');
    });

    it('nulls ai_crisis_events.ai_session_id when the session is deleted', function (): void {
        $school = School::factory()->create();
        $eventId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): string {
            $student = User::factory()->create();
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'started_at' => now(),
            ]);

            $eventId = Str::uuid()->toString();
            DB::table('ai_crisis_events')->insert([
                'id' => $eventId,
                'student_id' => $student->id,
                'trigger_source' => 'test',
                'category' => 'test',
                'action_taken' => 'none',
                'ai_session_id' => $session->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $session->delete();

            return $eventId;
        });

        expect(DB::table('ai_crisis_events')->where('id', $eventId)->value('ai_session_id'))->toBeNull();
    });

    it('persists a vlm result row linked to a session', function (): void {
        $school = School::factory()->create();
        $sessionId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): string {
            $student = User::factory()->create();
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'started_at' => now(),
            ]);

            AiVlmResult::query()->create([
                'ai_session_id' => $session->id,
                'trigger_type' => VlmTriggerType::Manual,
                'image_hash' => str_repeat('a', 64),
            ]);

            return $session->id;
        });

        expect(DB::table('ai_vlm_results')->where('ai_session_id', $sessionId)->exists())->toBeTrue();
    });
});
