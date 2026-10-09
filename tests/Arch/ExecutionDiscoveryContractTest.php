<?php

declare(strict_types=1);

it('includes Identity feature tests once in the same module-suite shape', function (): void {
    $document = new DOMDocument;
    $document->load(base_path('phpunit.xml'));
    $xpath = new DOMXPath($document);
    $nodes = $xpath->query('/phpunit/testsuites/testsuite[@name="Feature"]/directory');
    if (! $nodes instanceof DOMNodeList) {
        throw new RuntimeException('Feature suite directories were not found.');
    }

    $directories = [];

    foreach ($nodes as $node) {
        if ($node instanceof DOMElement) {
            $directories[] = trim($node->textContent);
        }
    }

    expect($directories)->toBe([
        'tests/Feature',
        'modules/school/Contingent/tests',
        'modules/academy/Clubs/tests',
        'modules/identity/Identity/tests',
    ]);

    $methods = [
        'test_revoke_inserts_a_new_row_and_preserves_the_original_grant',
        'test_current_consent_is_last_writer_wins_per_scope_without_parent_priority',
        'test_school_and_platform_consents_have_distinct_grouping_and_school_scope_requires_a_school',
        'test_self_consent_uses_only_a_caller_supplied_age_threshold',
        'test_it_implements_all_child_account_creation_modes',
        'test_parent_self_service_links_existing_parent_and_child_accounts',
    ];
    $sources = '';

    foreach ([
        'modules/identity/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php',
        'modules/identity/Identity/tests/Feature/Onboarding/SettingsSchoolOnboardingServiceTest.php',
    ] as $path) {
        $contents = file_get_contents(base_path($path));
        if (! is_string($contents)) {
            throw new RuntimeException("Unreadable {$path}");
        }
        $sources .= $contents;
    }

    foreach ($methods as $method) {
        expect(substr_count($sources, 'function '.$method))->toBe(1);
    }
});

it('keeps the execution guideline on the container test scripts', function (): void {
    $guideline = file_get_contents(base_path('docs/05_AI/guidelines/subagents-and-workflows.md'));
    $strategy = file_get_contents(base_path('docs/03_Dev/Test_Strategy.md'));

    expect($guideline)->toContain('scripts/test-artisan.php')
        ->and($guideline)->toContain('scripts/run-test-artisan.php')
        ->and($guideline)->toContain('pestphp/pest')
        ->and($guideline)->toContain('vendor/bin/phpstan')
        ->and($guideline)->not->toContain('php8.4')
        ->and($guideline)->not->toContain('НЕ Pest')
        ->and($guideline)->not->toContain('phpstan отсутствует')
        ->and($guideline)->not->toContain('phpstan нет')
        ->and($guideline)->not->toContain('Миграции не добавлять')
        ->and($strategy)->toContain('scripts/test-artisan.php')
        ->and($strategy)->toContain('scripts/run-test-artisan.php')
        ->and($strategy)->not->toContain('php8.4');
});

it('registers both architecture directories and exposes the guarded module runner', function (): void {
    $document = new DOMDocument;
    $document->load(base_path('phpunit.xml'));
    $xpath = new DOMXPath($document);
    $nodes = $xpath->query('/phpunit/testsuites/testsuite[@name="Arch"]/directory');

    if (! $nodes instanceof DOMNodeList) {
        throw new RuntimeException('Arch suite directories were not found.');
    }

    $directories = [];
    foreach ($nodes as $node) {
        if ($node instanceof DOMElement) {
            $directories[] = trim($node->textContent);
        }
    }

    $makefile = file_get_contents(base_path('docker/Makefile'));
    $runner = file_get_contents(base_path('scripts/test-module.php'));

    expect($directories)->toBe(['tests/Arch', 'tests/Architecture'])
        ->and($makefile)->toContain('test-module:')
        ->and($makefile)->toContain('php scripts/test-module.php')
        ->and($runner)->toContain("scripts/test-resource-run.sh',\n            'test'")
        ->and($runner)->toContain('--module-manifest=')
        ->and($runner)->toContain('--list-tests-xml=')
        ->and($runner)->toContain('--log-junit=')
        ->and($runner)->toContain('--log-events-text=');
});
