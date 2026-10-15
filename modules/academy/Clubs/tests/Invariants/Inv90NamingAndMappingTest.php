<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

require_once __DIR__.'/bootstrap.php';

it('Inv90 excludes org_clubs from the Ed-Fi mapping table in section 7', function (): void {
    $schema = File::get((dirname(__DIR__, 5).'/docs/03_Dev/Database_Schema (Edufy).md'));
    preg_match('/## 7\. Маппинг на международные стандарты.*?(?=## 7\.1|\z)/s', $schema, $section);
    $mapping = $section[0] ?? $schema;

    expect($mapping)->not->toMatch('/\|\s*org_clubs\b/');
});

it('Inv90 keeps the word section out of Clubs module identifiers', function (): void {
    $violations = [];

    foreach (File::allFiles((dirname(__DIR__, 2).'/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $tokens = token_get_all(File::get($file->getPathname()));
        foreach ($tokens as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION], true)) {
                continue;
            }
            if (preg_match('/section/i', $token[1]) === 1) {
                $violations[] = str_replace(dirname(__DIR__, 5).'/', '', $file->getPathname()).':'.$token[2];
            }
        }
    }

    expect($violations)->toBe([]);
});
