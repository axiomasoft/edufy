<?php

declare(strict_types=1);

use ContentStudio\Application\FilesBinding\BindContentOriginalToFiles;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::commit();
    }
});

afterEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::beginTransaction();
});

it('denies Content visibility when source revision advances or rights revision is revoked/expired', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    app()->instance(ContentOriginalFilesBindingPort::class, $witness);

    $service = app(BindContentOriginalToFiles::class);

    $stale = $service->checkVisibility([
        'mode' => 'section_read',
        'source_revision' => 2,
        'expected_source_revision' => 1,
        'rights_revision' => 1,
    ]);
    expect($stale['allowed'])->toBeFalse()
        ->and($stale['reason'])->toBe('stale_source_revision');

    $revoked = $service->checkVisibility([
        'mode' => 'section_read',
        'source_revision' => 2,
        'expected_source_revision' => 2,
        'rights_revision' => 1,
        'rights_revoked' => true,
    ]);
    expect($revoked['allowed'])->toBeFalse()
        ->and($revoked['reason'])->toBe('rights_revoked_or_expired');
});
