<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;

/** Owner-local scoped boolean; never returns another school's data or bypasses Eloquent tenancy. */
final readonly class ModuleReadAuthority
{
    public function __construct(private TenantContext $tenant) {}

    public function allows(string $moduleId, ?string $acceptedId = null): bool
    {
        ServiceCatalog::requireCapability('content.infrastructure.content.publishedmoduleeloquentreader.isPublished', 'content');

        return DB::selectOne('SELECT cnt_module_publication_current(?::uuid, ?::uuid, ?::uuid) AS allowed',
            [$moduleId, $this->tenant->key()->storedId(), $acceptedId])->allowed;
    }

    /**
     * Evaluate only caller-selected IDs after the scoped Eloquent read, so a concurrent withdrawal is rechecked.
     *
     * @param  list<array{module_id: string, accepted_id: string|null}>  $candidates
     * @return list<bool> Results retain the input positions, including duplicate IDs and differing receipts.
     */
    public function allowsMany(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }
        ServiceCatalog::requireCapability('content.infrastructure.content.publishedmoduleeloquentreader.isPublished', 'content');
        $schoolId = $this->tenant->key()->storedId();
        $allowed = array_fill(0, count($candidates), false);
        foreach (array_chunk($candidates, 500, true) as $chunk) {
            $values = $bindings = [];
            foreach ($chunk as $position => $candidate) {
                $values[] = '(?::integer, ?::uuid, ?::uuid)';
                array_push($bindings, $position, $candidate['module_id'], $candidate['accepted_id']);
            }
            // The VALUES carrier contains only supplied IDs; these are the same scoped boolean functions as allows().
            $rows = DB::select('SELECT requested.position, cnt_module_publication_current(requested.module_id, ?::uuid, requested.accepted_id) AS allowed FROM (VALUES '
                .implode(', ', $values).') AS requested(position, module_id, accepted_id)', [$schoolId, ...$bindings]);
            foreach ($rows as $row) {
                $allowed[(int) $row->position] = (bool) $row->allowed;
            }
        }

        return $allowed;
    }
}
