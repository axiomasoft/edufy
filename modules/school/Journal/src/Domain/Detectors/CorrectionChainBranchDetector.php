<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Edufy\Kernel\Tenancy\TenantContext;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;

final readonly class CorrectionChainBranchDetector
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> Root IDs of correction chains with more than one leaf. */
    public function rootIds(): array
    {
        $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');
        $parents = [];
        $children = [];
        foreach (Mark::query()->get(['id', 'corrects_mark_id']) as $mark) {
            $parents[$mark->id] = $mark->corrects_mark_id;
            if ($mark->corrects_mark_id !== null) {
                $children[$mark->corrects_mark_id][] = $mark->id;
            }
        }

        $roots = [];
        foreach ($children as $parentId => $childIds) {
            if (count($childIds) < 2) {
                continue;
            }
            $roots[] = $this->rootId(markId: $parentId, parents: $parents);
        }
        $roots = array_values(array_unique($roots));
        sort($roots);

        return $roots;
    }

    /** @param array<string, string|null> $parents */
    private function rootId(string $markId, array $parents): string
    {
        $seen = [];
        while (($parentId = $parents[$markId] ?? null) !== null) {
            if (isset($seen[$markId])) {
                throw new JournalException('Цикл в истории оценки.');
            }
            $seen[$markId] = true;
            $markId = $parentId;
        }

        return $markId;
    }
}
