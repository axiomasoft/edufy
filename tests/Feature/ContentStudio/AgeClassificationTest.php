<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Classification\CourseAgeRating;
use ContentStudio\Application\Content\Classification\ModuleAgeClassificationException;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\AuditKey;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;

require_once __DIR__.'/support/PublicationSupport.php';

uses(RefreshDatabase::class);

it('rejects age_rating values outside the enum domain', function (): void {
    $module = CntModule::factory()->create();

    expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update(['age_rating' => '21+']))
        ->toThrow(QueryException::class);
});

it('rejects classification without a non-empty basis', function (): void {
    $module = CntModule::factory()->create();
    $actor = User::factory()->create();

    expect(fn () => app(ClassifyModuleAge::class)->execute(
        moduleId: $module->id,
        actorId: $actor->id,
        rating: AgeRating::TwelvePlus,
        basis: '   ',
    ))->toThrow(ModuleAgeClassificationException::class);
});

it('allows re-classification before publication and writes an audit trail', function (): void {
    $module = CntModule::factory()->create(['status' => ContentModuleStatus::QaPending->value]);
    $actor = User::factory()->create();
    $writes = [];
    app()->instance(AuditPort::class, new class($writes) implements AuditPort
    {
        /** @param  list<AuditRecord>  $writes */
        public function __construct(private array &$writes) {}

        public function write(AuditRecord $record): AuditKey
        {
            $this->writes[] = $record;

            return new AuditKey(id: 1, createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });

    $action = app(ClassifyModuleAge::class);
    $action->execute(moduleId: $module->id, actorId: $actor->id, rating: AgeRating::SixPlus, basis: 'Первая оценка.');
    $action->execute(moduleId: $module->id, actorId: $actor->id, rating: AgeRating::TwelvePlus, basis: 'Уточнение после QA.');

    $module->refresh();
    expect($module->age_rating)->toBe(AgeRating::TwelvePlus)
        ->and($module->age_rating_basis)->toBe('Уточнение после QA.')
        ->and($writes)->toHaveCount(2)
        ->and($writes[0]->action)->toBe('content.module.age_classified')
        ->and($writes[1]->payload['previous_age_rating'])->toBe(AgeRating::SixPlus->value);
});

it('rejects classification after the module is published', function (): void {
    $module = publishedCntModuleFixture();
    $actor = User::factory()->create();

    expect(fn () => app(ClassifyModuleAge::class)->execute(
        moduleId: $module->id,
        actorId: $actor->id,
        rating: AgeRating::SixPlus,
        basis: 'Поздняя попытка.',
    ))->toThrow(ModuleAgeClassificationException::class);
});

it('derives course age rating as max over published modules only', function (): void {
    $course = CntCourse::factory()->create();

    CntModule::factory()->create([
        'course_id' => $course->id,
        'sequence' => 1,
        'status' => ContentModuleStatus::Published->value,
        'age_rating' => AgeRating::SixPlus->value,
        'age_rating_basis' => 'Модуль 1.',
        'age_rated_by' => User::factory(),
        'age_rated_at' => now('UTC'),
        'production_manifest' => minimalProductionManifestPayload(),
    ]);

    CntModule::factory()->create([
        'course_id' => $course->id,
        'sequence' => 2,
        'status' => ContentModuleStatus::Published->value,
        'age_rating' => AgeRating::SixteenPlus->value,
        'age_rating_basis' => 'Модуль 2.',
        'age_rated_by' => User::factory(),
        'age_rated_at' => now('UTC'),
        'production_manifest' => minimalProductionManifestPayload(),
    ]);

    CntModule::factory()->create([
        'course_id' => $course->id,
        'sequence' => 3,
        'status' => ContentModuleStatus::QaPending->value,
        'age_rating' => AgeRating::EighteenPlus->value,
        'age_rating_basis' => 'Черновик.',
        'age_rated_by' => User::factory(),
        'age_rated_at' => now('UTC'),
    ]);

    expect(app(CourseAgeRating::class)->of(courseId: $course->id))->toBe(AgeRating::SixteenPlus);
});
