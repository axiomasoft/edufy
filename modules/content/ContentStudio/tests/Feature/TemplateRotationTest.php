<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Pipeline\SelectTemplate;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntTemplate;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\Discipline;

require_once __DIR__.'/support/PipelineSupport.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedContentPipeline();
    $this->school = contentPipelineSchool();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('excludes the last five templates on the sixth run when six templates exist', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $discipline = Discipline::factory()->create();
        $course = CntCourse::factory()->create(['discipline_id' => $discipline->id]);
        $templates = CntTemplate::factory()->count(6)->create();
        $scope = contentPipelineScope(school: $this->school);

        app(SettingsPort::class)->put(key: 'content.template_rotation_window', level: 'school', scopeId: $this->school->id, value: 5);

        foreach (range(1, 5) as $index) {
            $module = CntModule::factory()->create(['course_id' => $course->id, 'sequence' => $index]);
            CntScript::factory()->create([
                'module_id' => $module->id,
                'template_id' => $templates[$index - 1]->id,
                'version' => 1,
            ]);
        }

        $sixthModule = CntModule::factory()->create(['course_id' => $course->id, 'sequence' => 6]);
        $picked = app(SelectTemplate::class)->execute(courseId: $course->id, moduleId: $sixthModule->id, scopeIds: $scope);

        expect($picked->id)->toBe($templates[5]->id);
    });
});

it('collapses the rotation window when only three templates exist and still picks one', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $discipline = Discipline::factory()->create();
        $course = CntCourse::factory()->create(['discipline_id' => $discipline->id]);
        $templates = CntTemplate::factory()->count(3)->create();
        $scope = contentPipelineScope(school: $this->school);

        app(SettingsPort::class)->put(key: 'content.template_rotation_window', level: 'school', scopeId: $this->school->id, value: 5);

        foreach ($templates as $index => $template) {
            $module = CntModule::factory()->create(['course_id' => $course->id, 'sequence' => $index + 1]);
            CntScript::factory()->create(['module_id' => $module->id, 'template_id' => $template->id]);
        }

        $target = CntModule::factory()->create(['course_id' => $course->id, 'sequence' => 4]);
        $picked = app(SelectTemplate::class)->execute(courseId: $course->id, moduleId: $target->id, scopeIds: $scope);

        expect($templates->pluck('id'))->toContain($picked->id);
    });
});

it('picks the same template for the same deterministic seed', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $course = CntCourse::factory()->create();
        CntTemplate::factory()->count(4)->create();
        $scope = contentPipelineScope(school: $this->school);
        $module = CntModule::factory()->create(['course_id' => $course->id, 'sequence' => 1]);

        $first = app(SelectTemplate::class)->execute(courseId: $course->id, moduleId: $module->id, scopeIds: $scope, rotationSeed: 42);
        $second = app(SelectTemplate::class)->execute(courseId: $course->id, moduleId: $module->id, scopeIds: $scope, rotationSeed: 42);

        expect($second->id)->toBe($first->id);
    });
});
