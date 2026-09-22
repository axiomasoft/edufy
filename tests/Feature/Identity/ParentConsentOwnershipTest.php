<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Identity\Database\Factories\ConsentFactory;
use Identity\Database\Factories\ParentLinkFactory;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\DataLifecycleRegistry;
use Tests\TestCase;

final class ParentConsentOwnershipTest extends TestCase
{
    public function test_identity_is_the_single_owner_of_parent_links_and_consents(): void
    {
        $this->assertSame(
            [base_path('Modules/Identity/src/Domain/Models/ParentLink.php')],
            glob(base_path('Modules/*/src/Domain/Models/ParentLink.php')),
        );
        $this->assertSame(
            [base_path('Modules/Identity/src/Domain/Models/Consent.php')],
            glob(base_path('Modules/*/src/Domain/Models/Consent.php')),
        );
        $this->assertSame(
            [base_path('Modules/Identity/database/factories/ParentLinkFactory.php')],
            glob(base_path('Modules/*/database/factories/ParentLinkFactory.php')),
        );
        $this->assertSame(
            [base_path('Modules/Identity/database/factories/ConsentFactory.php')],
            glob(base_path('Modules/*/database/factories/ConsentFactory.php')),
        );

        $this->assertInstanceOf(ParentLinkFactory::class, ParentLink::factory());
        $this->assertInstanceOf(ConsentFactory::class, Consent::factory());
    }

    public function test_original_migration_names_and_identity_lifecycle_registration_are_preserved(): void
    {
        $migrationNames = [
            '2026_09_13_020101_create_idt_parent_links_table',
            '2026_09_13_020102_create_idt_consents_table',
        ];

        foreach ($migrationNames as $migrationName) {
            $this->assertSame(
                [base_path("Modules/Identity/database/migrations/{$migrationName}.php")],
                glob(base_path("Modules/*/database/migrations/{$migrationName}.php")),
            );
        }

        $this->assertSame(
            $migrationNames,
            DB::table('migrations')
                ->whereIn('migration', $migrationNames)
                ->orderBy('migration')
                ->pluck('migration')
                ->all(),
        );

        $lifecycle = app(DataLifecycleRegistry::class);

        $this->assertInstanceOf(IdentityErasureHandler::class, $lifecycle->erasureFor(ParentLink::class));
        $this->assertInstanceOf(IdentityErasureHandler::class, $lifecycle->erasureFor(Consent::class));
    }
}
