<?php

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class IdentityParentConsentOwnershipTest extends TestCase
{
    public function test_only_identity_module_declares_eloquent_models_for_idt_parent_links_and_consents(): void
    {
        $owners = [];
        foreach (File::allFiles(base_path('Modules')) as $file) {
            if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/Domain/Models/')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source)) {
                continue;
            }
            if (preg_match("/#\\[Table\\(name:\\s*'idt_(?:parent_links|consents)'\\)\\]/", $source) !== 1) {
                continue;
            }
            $owners[] = str_replace(base_path().'/', '', $file->getPathname());
        }

        sort($owners);
        self::assertSame(
            [
                'Modules/Identity/src/Domain/Models/Consent.php',
                'Modules/Identity/src/Domain/Models/ParentLink.php',
            ],
            $owners,
        );
    }

    public function test_contingent_module_has_no_domain_models_named_consent_or_parent_link(): void
    {
        $path = base_path('Modules/Contingent/src/Domain/Models');
        self::assertDirectoryExists($path);
        $names = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob($path.'/*.php') ?: [],
        );
        self::assertNotContains('Consent', $names);
        self::assertNotContains('ParentLink', $names);
    }
}
