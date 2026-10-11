<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('creates the ten cnt and vid domain tables', function (): void {
    foreach ([
        'cnt_style_profiles',
        'cnt_templates',
        'cnt_courses',
        'cnt_modules',
        'cnt_scripts',
        'vid_storyboards',
        'vid_scenes',
        'vid_generation_jobs',
        'vid_assets',
        'cnt_qa_reviews',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(grepSchoolIdInContentMigrations())->toBe(0);
});

it('rejects vid_assets rows without generation_job_id', function (): void {
    $module = CntModule::factory()->create();

    expect(fn () => DB::table('vid_assets')->insert([
        'id' => (string) Str::uuid(),
        'module_id' => $module->id,
        'scene_id' => null,
        'asset_type' => VidAssetType::VideoClip->value,
        'storage_ref' => 's3://probe',
        'generation_job_id' => null,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]))->toThrow(QueryException::class);
});

it('allows vid_generation_jobs with a null output_asset_id', function (): void {
    $job = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => VidGenerationJob::factory()->create(['output_asset_id' => null]),
    );

    expect($job->refresh()->output_asset_id)->toBeNull();
});

it('links generation jobs and assets in one transaction and rolls back cleanly', function (): void {
    $module = CntModule::factory()->create();

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($module): void {
        $aiTask = AiTask::factory()->create();

        DB::transaction(function () use ($module, $aiTask): void {
            $jobId = (string) Str::uuid();
            DB::table('vid_generation_jobs')->insert([
                'id' => $jobId,
                'module_id' => $module->id,
                'scene_id' => null,
                'job_type' => VidJobType::Tts->value,
                'provider_adapter' => 'elevenlabs',
                'status' => VidJobStatus::Queued->value,
                'attempt' => 1,
                'ai_task_id' => $aiTask->id,
                'output_asset_id' => null,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            $assetId = (string) Str::uuid();
            DB::table('vid_assets')->insert([
                'id' => $assetId,
                'module_id' => $module->id,
                'scene_id' => null,
                'asset_type' => VidAssetType::AudioTrack->value,
                'storage_ref' => 's3://audio',
                'generation_job_id' => $jobId,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            DB::table('vid_generation_jobs')->where('id', $jobId)->update(['output_asset_id' => $assetId]);

            throw new RuntimeException('rollback probe');
        });
    }))->toThrow(RuntimeException::class);

    expect(DB::table('vid_generation_jobs')->count())->toBe(0);
    expect(DB::table('vid_assets')->count())->toBe(0);
});

it('enforces a single qa review per module', function (): void {
    $module = CntModule::factory()->create();
    $reviewer = User::factory()->create();

    CntQaReview::factory()->create([
        'module_id' => $module->id,
        'reviewed_by' => $reviewer->id,
        'verdict' => QaReviewVerdict::Approved->value,
    ]);

    expect(fn () => CntQaReview::factory()->create([
        'module_id' => $module->id,
        'reviewed_by' => $reviewer->id,
        'verdict' => QaReviewVerdict::NeedsRework->value,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('nulls kb pretraining video_ref when the linked vid asset is deleted', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $student = User::factory()->create();
        $topic = KbTopic::factory()->create();
        $module = CntModule::factory()->create();
        $job = VidGenerationJob::factory()->create(['module_id' => $module->id, 'output_asset_id' => null]);
        $asset = VidAsset::factory()->create([
            'module_id' => $module->id,
            'generation_job_id' => $job->id,
        ]);
        $job->update(['output_asset_id' => $asset->id]);

        $completion = KbPretrainingCompletion::factory()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'video_ref' => $asset->id,
        ]);

        $asset->delete();

        expect($completion->refresh()->video_ref)->toBeNull();
        expect(KbPretrainingCompletion::query()->find($completion->id))->not->toBeNull();
    });
});

it('validates content studio content migrations with migrate pretend', function (): void {
    $path = 'modules/content/ContentStudio/database/migrations';
    $contentMigrations = array_values(array_filter(
        scandir(base_path($path)) ?: [],
        fn (string $file): bool => str_contains($file, '_cnt_') || str_contains($file, '_vid_') || str_contains($file, 'video_ref') || str_contains($file, 'content_settings'),
    ));

    foreach ($contentMigrations as $file) {
        expect(Artisan::call('migrate', [
            '--path' => $path.'/'.$file,
            '--pretend' => true,
            '--force' => true,
        ]))->toBe(0);
    }
});

function grepSchoolIdInContentMigrations(): int
{
    $count = 0;
    foreach (glob(base_path('modules/content/ContentStudio/database/migrations/*_cnt_*.php')) ?: [] as $file) {
        $contents = file_get_contents($file);
        if ($contents !== false && str_contains($contents, 'school_id')) {
            $count++;
        }
    }
    foreach (glob(base_path('modules/content/ContentStudio/database/migrations/*_vid_*.php')) ?: [] as $file) {
        $contents = file_get_contents($file);
        if ($contents !== false && str_contains($contents, 'school_id')) {
            $count++;
        }
    }

    return $count;
}
