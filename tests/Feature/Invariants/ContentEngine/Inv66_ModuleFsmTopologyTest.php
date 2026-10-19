<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Infrastructure\Detectors\IllegalModuleStatusTransitionDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants inv 66', function (): void {
    it('records only legal module status transitions in the audit tail', function (): void {
        expect(contentRunDetector(fn () => app(IllegalModuleStatusTransitionDetector::class)->violationCount()))->toBe(0);
    });

    it('detector flags transitions outside the module FSM topology', function (): void {
        $detector = app(IllegalModuleStatusTransitionDetector::class);

        expect($detector->isIllegalTransition(
            fromStatus: ContentModuleStatus::Decomposed->value,
            toStatus: ContentModuleStatus::Published->value,
        ))->toBeTrue()
            ->and($detector->isIllegalTransition(
                fromStatus: ContentModuleStatus::QaPending->value,
                toStatus: ContentModuleStatus::Published->value,
            ))->toBeFalse();
    });

    it('negative ritual: direct status update outside named edges is blocked', function (): void {
        seedContentPipeline();
        contentInvariantBindAudit();
        $school = contentPipelineSchool();
        $module = contentPipelineModule(school: $school);

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($module): void {
            expect(fn () => $module->update(['status' => ContentModuleStatus::Published->value]))
                ->toThrow(LogicException::class);

            expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update([
                'status' => ContentModuleStatus::Published->value,
            ]))->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.');
        });
    });
});
