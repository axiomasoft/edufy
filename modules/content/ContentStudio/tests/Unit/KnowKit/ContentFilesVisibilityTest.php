<?php

declare(strict_types=1);

use ContentStudio\Application\FilesBinding\BindContentOriginalToFiles;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;

it('distinguishes Community bounded student-safe section read from full original download, training, and provider transfer', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    $service = new BindContentOriginalToFiles($witness);

    $communityAttempt = $service->checkVisibility([
        'mode' => 'full_original_download',
        'caller_handler' => 'community_section_visibility',
        'source_revision' => 1,
        'expected_source_revision' => 1,
        'rights_revision' => 1,
    ]);
    expect($communityAttempt['allowed'])->toBeFalse()
        ->and($communityAttempt['reason'])->toBe('community_section_handler_cannot_authorize_original_download');

    $trainingAttempt = $service->checkVisibility([
        'mode' => 'model_training',
        'explicit_action_grant' => false,
        'source_revision' => 1,
        'expected_source_revision' => 1,
        'rights_revision' => 1,
    ]);
    expect($trainingAttempt['allowed'])->toBeFalse()
        ->and($trainingAttempt['reason'])->toBe('training_and_provider_transfer_denied_by_default');

    $boundedSection = $service->checkVisibility([
        'mode' => 'section_read',
        'source_revision' => 1,
        'expected_source_revision' => 1,
        'rights_revision' => 1,
    ]);
    expect($boundedSection['allowed'])->toBeTrue();
});
