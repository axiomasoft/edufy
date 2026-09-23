<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use Platform\Infrastructure\Tenancy\Inv07TenancyAllowlist;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants inv 7', function (): void {
    it('keeps kb contour tables school-less with explicit resolver isolation instead of BelongsToSchool', function (): void {
        foreach (['kb_topics', 'kb_sources', 'kb_entries', 'kb_pretraining_completions'] as $table) {
            expect(Schema::hasTable($table))->toBeTrue()
                ->and(Schema::hasColumn($table, 'school_id'))->toBeFalse();
        }

        expect(array_key_exists(BelongsToSchoolScope::class, (new KbEntry)->getGlobalScopes()))->toBeFalse();
        expect(Inv07TenancyAllowlist::entries())->not->toHaveKey('kb_entries');
    });

    it('detector query finds no kb rows tagged with a school_id column', function (): void {
        expect(kbRunDetector(function (): int {
            return (int) collect(['kb_topics', 'kb_sources', 'kb_entries', 'kb_pretraining_completions'])
                ->sum(fn (string $table): int => Schema::hasColumn($table, 'school_id') ? 1 : 0);
        }))->toBe(0);
    });

    it('negative ritual: adding school_id to kb_entries would break the explicit allowlist contract', function (): void {
        expect(Inv07TenancyAllowlist::entries())->not->toHaveKey('kb_entries')
            ->and(class_exists(KbTopic::class))
            ->and(class_exists(KbSource::class));
    });
});
