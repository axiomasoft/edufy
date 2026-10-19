<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('permits no production UPDATE or DELETE path for idt_consents', function (): void {
    $violations = [];

    foreach (File::allFiles(base_path('modules/identity/Identity/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        $source = File::get($file->getPathname());
        $hasRawMutation = preg_match('/(?:UPDATE|DELETE\\s+FROM)\\s+["`]?idt_consents\\b/i', $source) === 1;
        $hasBuilderMutation = preg_match('/(?:DB::table|->from)\\(\\s*["\']idt_consents["\']\\s*\\).*?->\\s*(?:update|delete|forceDelete)\\s*\\(/is', $source) === 1;
        $hasModelMutation = preg_match('/\\bConsent::(?:query\\(\\))?.*?->\\s*(?:update|delete|forceDelete)\\s*\\(/is', $source) === 1;

        if ($hasRawMutation || $hasBuilderMutation || $hasModelMutation) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
