<?php

declare(strict_types=1);

namespace Clubs\Tests\Invariants;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

final class Inv90NamingAndMappingTest extends TestCase
{
    public function test_ed_fi_mapping_excludes_org_clubs(): void
    {
        $schema = (new Filesystem)->get(dirname(__DIR__, 5).'/docs/architecture/reference/education-data.md');
        self::assertSame(1, preg_match('/^## Education data mapping\R(.*?)(?=^## |\z)/ms', $schema, $section));
        self::assertDoesNotMatchRegularExpression('/\|\s*org_clubs\b/', $section[1]);
    }

    public function test_clubs_identifiers_exclude_the_word_section(): void
    {
        $filesystem = new Filesystem;
        $violations = [];

        foreach ($filesystem->allFiles(dirname(__DIR__, 2).'/src') as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all($filesystem->get($file->getPathname()));
            foreach ($tokens as $token) {
                if (! is_array($token) || ! in_array($token[0], [T_STRING, T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION], true)) {
                    continue;
                }
                if (preg_match('/section/i', $token[1]) === 1) {
                    $violations[] = str_replace(dirname(__DIR__, 5).'/', '', $file->getPathname()).':'.$token[2];
                }
            }
        }

        self::assertSame([], $violations);
    }
}
