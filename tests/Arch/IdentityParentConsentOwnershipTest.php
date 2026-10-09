<?php

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class IdentityParentConsentOwnershipTest extends TestCase
{
    use RefreshDatabase;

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
                'modules/identity/Identity/src/Domain/Models/Consent.php',
                'modules/identity/Identity/src/Domain/Models/ParentLink.php',
            ],
            $owners,
        );
    }

    public function test_contingent_module_has_no_domain_models_named_consent_or_parent_link(): void
    {
        $path = base_path('modules/school/Contingent/src/Domain/Models');
        self::assertDirectoryExists($path);
        $names = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob($path.'/*.php') ?: [],
        );
        self::assertNotContains('Consent', $names);
        self::assertNotContains('ParentLink', $names);
    }

    public function test_every_user_foreign_key_has_an_enabled_alias_write_guard(): void
    {
        $missing = DB::select(<<<'SQL'
            SELECT c.conrelid::regclass::text AS carrier, a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
            WHERE c.contype = 'f' AND c.confrelid = 'users'::regclass AND c.conrelid <> 'users'::regclass
              AND NOT EXISTS (
                SELECT 1 FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
                WHERE t.tgrelid = c.conrelid AND p.proname = 'idt_guard_canonical_reference'
                  AND t.tgenabled = 'O' AND (t.tgtype::int & 23) = 23
                  AND a.attname = ANY(string_to_array(encode(t.tgargs, 'escape'), E'\\000'))
              )
            SQL);
        $this->assertSame([], $missing);
        $coverage = DB::select("SELECT oid FROM pg_trigger WHERE tgname = 'idt_canonical_reference'");
        $this->assertGreaterThan(50, count($coverage));
    }
}
