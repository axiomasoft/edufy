<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Domain\Content\Models\CntModule;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** A prepared School read is evidence of scope, never a publisher/reviewer grant. */
final readonly class ModulePublicationScope
{
    public function __construct(private ClassDirectory $classes, private TenantContext $tenant) {}

    /** @return array{scope_type: ?string, scope_id: ?string, school_id: ?string} */
    public function prepare(string $moduleId): array
    {
        ServiceCatalog::requireCapability('content.application.content.publication.publicationguards.hasApprovedQaReview', 'content');
        $entry = CntModule::query()->with('course.kbEntry')->findOrFail($moduleId)->course?->kbEntry
            ?? throw new LogicException('Module scope is incomplete.');
        $school = match ($entry->scope_type) {
            null => $entry->scope_id === null ? null : throw new LogicException('Invalid platform scope.'),
            'org_schools' => $entry->scope_id ?? throw new LogicException('School scope requires an id.'),
            'org_classes' => $this->classSchool($entry->scope_id),
            default => throw new LogicException('Unsupported module publication scope.'),
        };
        $scope = ['scope_type' => $entry->scope_type, 'scope_id' => $entry->scope_id, 'school_id' => $school];
        $this->assertCurrent($moduleId, $scope);

        return $scope;
    }

    /** SQL-only revalidation after all foreign preparation. @param array<string, mixed> $scope */
    public function assertCurrent(string $moduleId, array $scope): void
    {
        ServiceCatalog::requireCapability('content.application.content.publication.publicationguards.hasApprovedQaReview', 'content');
        $entry = DB::selectOne('SELECT e.scope_type, e.scope_id FROM cnt_modules m JOIN cnt_courses c ON c.id = m.course_id JOIN kb_entries e ON e.id = c.kb_entry_id WHERE m.id = ?', [$moduleId]);
        if ($entry === null || $entry->scope_type !== $scope['scope_type'] || $entry->scope_id !== $scope['scope_id']
            || $this->tenant->key()->storedId() !== $scope['school_id']) {
            throw new LogicException('Module publication requires the exact current owner school scope.');
        }
    }

    private function classSchool(?string $classId): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Class-to-school preparation requires no caller transaction.');
        }

        return $classId === null ? throw new LogicException('Class scope requires an id.')
            : ($this->classes->schoolIdOfClass($classId) ?? throw new LogicException('Module class school unavailable.'));
    }
}
