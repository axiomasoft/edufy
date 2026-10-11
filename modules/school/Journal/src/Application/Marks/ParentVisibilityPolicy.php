<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Journal\Application\Ports\Identity\ParentRelationshipReader;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\ParentVisibility;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;
use Journal\Domain\Queries\EffectiveMarkQuery;

final readonly class ParentVisibilityPolicy implements ParentVisibility
{
    public function __construct(private SettingsPort $settings, private ParentRelationshipReader $parents, private TenantContext $tenant, private EffectiveMarkQuery $query) {}

    public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
    {
        $result = array_fill_keys($markIds, false);
        $delay = $this->delay('jrn.parent_sees_marks_delay_hours');
        $schoolId = $this->tenant->key()->storedId();
        $scopeIds = $schoolId === null ? [] : ['school' => $schoolId];
        $hideDisputes = (bool) $this->settings->resolve(key: 'jrn.dispute_hides_mark_pending_review', scopeIds: $scopeIds);
        foreach (array_chunk(array_values(array_unique($markIds)), 200) as $batch) {
            $rows = Mark::query()->whereIn(column: 'id', values: $batch)->get();
            $children = $this->parents->childrenAmong(parentId: $parentId, studentIds: ModelSnapshot::stringList($rows->pluck('student_id')->all()));
            $roots = $this->query->roots(markIds: ModelSnapshot::stringList($rows->pluck('id')->all()));
            $current = $this->query->effective(rootIds: array_values(array_unique($roots)));
            $pendingRoots = [];
            if ($hideDisputes) {
                // Споры по любой версии принадлежат той же логической оценке.
                $chains = $this->query->chains(rootIds: array_values(array_unique($roots)));
                foreach (array_chunk(array_keys($chains), 200) as $ids) {
                    $disputed = ModelSnapshot::stringList(MarkDispute::query()->whereIn(column: 'mark_id', values: $ids)->whereIn(column: 'status', values: ['open', 'under_review'])->pluck('mark_id')->all());
                    foreach ($disputed as $id) {
                        $rootId = $chains[$id] ?? null;
                        if (is_string($rootId)) {
                            $pendingRoots[$rootId] = true;
                        }
                    }
                }
            }
            foreach ($rows as $row) {
                $root = $roots[$row->id] ?? null;
                $result[$row->id] = in_array($row->student_id, $children, true)
                    && $root !== null && ($current[$root]->id ?? null) === $row->id
                    && ! isset($pendingRoots[$root]) && $at->getTimestamp() >= $row->created_at->getTimestamp() + $delay * 3600;
            }
        }

        return $result;
    }

    public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
    {
        $result = array_fill_keys($noteIds, false);
        $delay = $this->delay('jrn.parent_sees_behavior_delay_hours');
        foreach (array_chunk(array_values(array_unique($noteIds)), 200) as $batch) {
            $rows = BehaviorNote::query()->whereIn(column: 'id', values: $batch)->get();
            $children = $this->parents->childrenAmong(parentId: $parentId, studentIds: ModelSnapshot::stringList($rows->pluck('student_id')->all()));
            foreach ($rows as $row) {
                $result[$row->id] = $row->is_visible_to_parent && in_array($row->student_id, $children, true)
                    && $at->getTimestamp() >= $row->created_at->getTimestamp() + $delay * 3600;
            }
        }

        return $result;
    }

    private function delay(string $key): int
    {
        $schoolId = $this->tenant->key()->storedId();

        return ModelSnapshot::intFromScalar($this->settings->resolve(
            key: $key,
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        ));
    }
}
