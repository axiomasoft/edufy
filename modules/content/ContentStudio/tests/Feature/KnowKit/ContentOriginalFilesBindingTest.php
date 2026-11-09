<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ContentStudio\Application\FilesBinding\BindContentOriginalToFiles;
use ContentStudio\Application\Knowledge\Rights\MaterialRightsLifecycleService;
use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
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

it('persists KbMaterialOriginal and KbMaterialRightsRevision on PG16 and binds to Files under content_runtime', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    app()->instance(MaterialOriginalCustodyPort::class, $witness);
    app()->instance(MaterialRightsAuthorityPort::class, $witness);
    app()->instance(ContentOriginalFilesBindingPort::class, $witness);

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'legal_status' => KbLegalStatus::Approved->value,
            'public_domain_basis' => 'Publisher textbook contract #42',
        ]);

        $lifecycle = app(MaterialRightsLifecycleService::class);
        $original = $lifecycle->bindOriginal([
            'operation_id' => '01950000-0000-7000-8000-000000003101',
            'source_id' => $source->id,
            'expected_source_revision' => 1,
            'file_version_id' => '01950000-0000-7000-8000-000000003102',
            'version_number' => 1,
            'sha256' => str_repeat('a', 64),
            'size_bytes' => 65536,
            'content_type' => 'application/pdf',
            'actor_id' => '01950000-0000-7000-8000-000000003199',
        ]);

        $rights = $lifecycle->recordRightsRevision([
            'operation_id' => '01950000-0000-7000-8000-000000003103',
            'source_id' => $source->id,
            'expected_source_revision' => 1,
            'original_id' => $original->id,
            'expected_predecessor_revision' => null,
            'reviewer_id' => '01950000-0000-7000-8000-000000003199',
            'evidence_ref' => 'evidence://contract-42',
            'rights_basis' => 'publisher_license',
            'basis_reference' => 'License #42',
            'processing_policy_ref' => 'policy://content/m1',
            'processing_policy_revision' => 'v1',
            'allowed_actions' => ['acquisition.storage', 'ocr.extraction', 'transformation.publication', 'lesson.read'],
            'allowed_purposes' => ['lesson.read', 'book.extraction'],
            'allowed_audiences' => ['student', 'teacher'],
            'age_min' => 10,
            'age_max' => 18,
            'allowed_regions' => ['RU'],
            'effective_from' => CarbonImmutable::now()->subHour(),
            'expires_at' => CarbonImmutable::now()->addYear(),
        ]);

        $bindingReceipt = app(BindContentOriginalToFiles::class)->bind([
            'operation_id' => '01950000-0000-7000-8000-000000003104',
            'source_id' => $source->id,
            'source_revision' => $source->source_revision,
            'expected_source_revision' => 1,
            'original_id' => $original->id,
            'rights_revision' => $rights->rights_revision,
            'file_version_id' => $original->file_version_id,
            'version_number' => $original->version_number,
            'sha256' => $original->sha256,
            'size_bytes' => (int) $original->size_bytes,
            'content_type' => $original->content_type,
            'reviewer_authenticated' => true,
            'processing_policy_ref' => $rights->processing_policy_ref,
            'processing_policy_revision' => $rights->processing_policy_revision,
        ]);

        expect($bindingReceipt->originalId)->toBe($original->id)
            ->and($bindingReceipt->rightsRevision)->toBe(1)
            ->and($bindingReceipt->status)->toBe('committed');
    });
});
