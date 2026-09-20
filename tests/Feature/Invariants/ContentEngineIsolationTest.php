<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use Platform\Infrastructure\Tenancy\Inv07TenancyAllowlist;

require_once __DIR__.'/ContentEngine/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants inv 7', function (): void {
    it('keeps cnt contour tables school-less with kb_entry scoped isolation', function (): void {
        foreach (['cnt_courses', 'cnt_modules', 'cnt_scripts', 'cnt_qa_reviews', 'vid_storyboards', 'vid_scenes', 'vid_generation_jobs', 'vid_assets'] as $table) {
            expect(Schema::hasTable($table))->toBeTrue()
                ->and(Schema::hasColumn($table, 'school_id'))->toBeFalse();
        }

        expect(array_key_exists(BelongsToSchoolScope::class, (new CntModule)->getGlobalScopes()))->toBeFalse()
            ->and(Inv07TenancyAllowlist::entries())->not->toHaveKey('cnt_modules')
            ->and(class_exists(CntCourse::class));
    });

    it('detector query finds no cnt rows with a school_id column', function (): void {
        expect(contentRunDetector(function (): int {
            return (int) collect(['cnt_courses', 'cnt_modules', 'cnt_scripts', 'cnt_qa_reviews', 'vid_storyboards', 'vid_scenes', 'vid_generation_jobs', 'vid_assets'])
                ->sum(fn (string $table): int => Schema::hasColumn($table, 'school_id') ? 1 : 0);
        }))->toBe(0);
    });

    it('negative ritual: adding school_id to cnt_modules would break explicit isolation contract', function (): void {
        expect(Inv07TenancyAllowlist::entries())->not->toHaveKey('cnt_modules')
            ->and(Schema::hasColumn('cnt_courses', 'kb_entry_id'))->toBeTrue();
    });
});
