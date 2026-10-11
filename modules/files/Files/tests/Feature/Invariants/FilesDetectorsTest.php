<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\Hold;
use Files\Contracts\NamedFileReference;
use Files\Domain\Detectors\HeldPurgeCandidatesDetector;
use Files\Domain\Detectors\MorphlessFkDetector;
use Files\Domain\Detectors\OrphanFilesDetector;
use Files\Domain\Models\File;
use Files\Infrastructure\Registry\FilesLocalVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('returns deliberately corrupted file rows from every operational detector', function (): void {
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    $school = (string) Str::uuid7();
    $uploader = (string) Str::uuid7();
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');
    $carrier = (string) Str::uuid7();
    $otherCarrier = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $uploader, $now, $carrier, $otherCarrier): void {
        $orphan = File::factory()->create(['school_id' => $school, 'uploaded_by' => $uploader, 'created_at' => $now->subDays(2)]);
        $partialMorph = File::factory()->create(['school_id' => $school, 'uploaded_by' => $uploader]);
        $partialMorph->forceFill(['attachable_type' => 'Files\\LocalCarrier', 'attachable_id' => null])->save();
        $morphlessNamedReference = File::factory()->create(['school_id' => $school, 'uploaded_by' => $uploader]);
        $mismatchedNamedReference = File::factory()->create(['school_id' => $school, 'uploaded_by' => $uploader]);
        $mismatchedNamedReference->forceFill(['attachable_type' => 'Files\\LocalCarrier', 'attachable_id' => $otherCarrier])->save();
        $held = File::factory()->create(['school_id' => $school, 'uploaded_by' => $uploader]);
        $held->forceFill(['created_at' => $now->subYears(2)])->save();
        app(Hold::class)->hold(fileId: $held->id, until: now()->addDay(), reason: 'academic_archive');

        app(AttachableRegistry::class)->register(
            attachableType: 'Files\\LocalCarrier',
            visibility: new FilesLocalVisibility,
            namedFileReferences: function () use ($carrier, $morphlessNamedReference, $mismatchedNamedReference): array {
                return [
                    new NamedFileReference('Files\\LocalCarrier', $carrier, $morphlessNamedReference->id),
                    new NamedFileReference('Files\\LocalCarrier', $carrier, $mismatchedNamedReference->id),
                ];
            },
        );

        expect(app(OrphanFilesDetector::class)->idsOlderThan(before: $now->subDay()))->toContain($orphan->id)
            ->and(app(MorphlessFkDetector::class)->ids())->toContain($partialMorph->id)
            ->toContain($morphlessNamedReference->id)
            ->toContain($mismatchedNamedReference->id)
            ->and(app(HeldPurgeCandidatesDetector::class)->ids(olderThan: $now->subYear(), at: $now))->toContain($held->id);
    });
});
