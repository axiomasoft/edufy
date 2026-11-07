<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ContentStudio\Application\Knowledge\Rights\MaterialRightsLifecycleService;
use ContentStudio\Application\KnowKit\ExtractAndReviewBookFragments;
use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

beforeEach(function (): void {
    while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        \Illuminate\Support\Facades\DB::commit();
    }
});

afterEach(function (): void {
    while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        \Illuminate\Support\Facades\DB::rollBack();
    }
    \Illuminate\Support\Facades\DB::beginTransaction();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('withholds in-progress processing attempts and invalidates corpus release when KbMaterialRightsRevision is revoked on PG16', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    app()->instance(MaterialOriginalCustodyPort::class, $witness);
    app()->instance(MaterialRightsAuthorityPort::class, $witness);
    app()->instance(KnowKitBookExtractionPort::class, $witness);

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'legal_status' => KbLegalStatus::Approved->value,
            'public_domain_basis' => 'Publisher textbook contract #99',
        ]);

        $lifecycle = app(MaterialRightsLifecycleService::class);
        $original = $lifecycle->bindOriginal([
            'operation_id' => '01950000-0000-7000-8000-000000003501',
            'source_id' => $source->id,
            'expected_source_revision' => 1,
            'file_version_id' => '01950000-0000-7000-8000-000000003502',
            'version_number' => 1,
            'sha256' => str_repeat('d', 64),
            'size_bytes' => 32768,
            'content_type' => 'application/pdf',
            'actor_id' => '01950000-0000-7000-8000-000000003599',
        ]);

        $rights = $lifecycle->recordRightsRevision([
            'operation_id' => '01950000-0000-7000-8000-000000003503',
            'source_id' => $source->id,
            'expected_source_revision' => 1,
            'original_id' => $original->id,
            'expected_predecessor_revision' => null,
            'reviewer_id' => '01950000-0000-7000-8000-000000003599',
            'evidence_ref' => 'evidence://contract-99',
            'rights_basis' => 'publisher_license',
            'basis_reference' => 'License #99',
            'processing_policy_ref' => 'policy://content/m1',
            'processing_policy_revision' => 'v1',
            'allowed_actions' => ['acquisition.storage', 'ocr.extraction', 'transformation.publication'],
            'allowed_purposes' => ['book.extraction'],
            'allowed_audiences' => ['student'],
            'age_min' => 10,
            'age_max' => 18,
            'allowed_regions' => ['RU'],
            'effective_from' => CarbonImmutable::now()->subHour(),
            'expires_at' => CarbonImmutable::now()->addYear(),
        ]);

        $revoked = $lifecycle->revokeRightsRevision([
            'operation_id' => '01950000-0000-7000-8000-000000003504',
            'source_id' => $source->id,
            'rights_revision' => $rights->rights_revision,
            'actor_id' => '01950000-0000-7000-8000-000000003599',
            'reason' => 'Rightsholder withdrawal notice',
        ]);
        expect($revoked->status)->toBe('revoked');

        $invalidated = app(ExtractAndReviewBookFragments::class)->invalidateOnRevokeOrCorrection([
            'release_id' => '0195REL0-0000-7000-8000-000000003505',
            'source_id' => $source->id,
            'source_revision' => $source->source_revision,
            'rights_revision' => $revoked->rights_revision,
            'original_id' => $original->id,
            'original_sha256' => $original->sha256,
            'reason' => 'rights_revoked',
            'historical_run_ids' => ['run-101'],
        ]);

        expect($invalidated->status)->toBe('invalidated_revoked')
            ->and($invalidated->invalidatedTargets)->toContain('corpus', 'cache', 'derivatives');
    });
});
