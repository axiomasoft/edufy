<?php

declare(strict_types=1);

namespace Journal\Domain\Queries;

use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Domain\Models\Mark;

final readonly class EffectiveMarkQuery
{
    /**
     * @param  list<string>  $rootIds
     * @return array<string, MarkData>
     */
    public function effective(array $rootIds): array
    {
        $result = [];
        $owners = [];
        foreach (array_chunk(array_values(array_unique($rootIds)), 200) as $batch) {
            foreach (Mark::query()->whereIn(column: 'id', values: $batch)->whereNull('corrects_mark_id')->get() as $row) {
                $owners[$row->id] = $row->id;
                $result[$row->id] = $this->data(mark: $row, rootId: $row->id);
            }
        }
        $seen = $owners;
        while ($owners !== []) {
            $next = [];
            foreach (array_chunk(array_keys($owners), 200) as $batch) {
                foreach (Mark::query()->whereIn(column: 'corrects_mark_id', values: $batch)->get() as $row) {
                    if (isset($seen[$row->id])) {
                        throw new JournalException('Цикл в истории оценки.');
                    }
                    $correctsMarkId = $row->corrects_mark_id;
                    if (! is_string($correctsMarkId)) {
                        throw new JournalException('Цикл в истории оценки.');
                    }
                    $root = $owners[$correctsMarkId];
                    $next[$row->id] = $seen[$row->id] = $root;
                    $result[$root] = $this->data(mark: $row, rootId: $root);
                }
            }
            $owners = $next;
        }

        return $result;
    }

    /**
     * @param  list<string>  $markIds
     * @return array<string, string>
     */
    public function roots(array $markIds): array
    {
        $pending = array_fill_keys(array_values(array_unique($markIds)), null);
        $links = [];
        while ($pending !== []) {
            $next = [];
            foreach (array_chunk(array_keys($pending), 200) as $batch) {
                foreach (Mark::query()->whereIn(column: 'id', values: $batch)->get() as $row) {
                    $links[$row->id] = $row->corrects_mark_id;
                    if ($row->corrects_mark_id !== null && ! array_key_exists($row->corrects_mark_id, $links)) {
                        $next[$row->corrects_mark_id] = null;
                    }
                }
            }
            $pending = $next;
        }
        $result = [];
        foreach ($markIds as $id) {
            $cursor = $id;
            $seen = [];
            while (array_key_exists($cursor, $links)) {
                if (isset($seen[$cursor])) {
                    throw new JournalException('Цикл в истории оценки.');
                }
                $seen[$cursor] = true;
                if ($links[$cursor] === null) {
                    $result[$id] = $cursor;
                    break;
                }
                $cursor = $links[$cursor];
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $rootIds
     * @return array<string, string> version ID => root ID
     */
    public function chains(array $rootIds): array
    {
        $all = [];
        foreach (array_chunk(array_values(array_unique($rootIds)), 200) as $batch) {
            foreach (Mark::query()->whereIn(column: 'id', values: $batch)->whereNull('corrects_mark_id')->pluck('id')->all() as $id) {
                if (! is_string($id)) {
                    throw new JournalException('Цикл в истории оценки.');
                }
                $all[$id] = $id;
            }
        }
        $owners = $all;
        while ($owners !== []) {
            $next = [];
            foreach (array_chunk(array_keys($owners), 200) as $batch) {
                foreach (Mark::query()->whereIn(column: 'corrects_mark_id', values: $batch)->get(['id', 'corrects_mark_id']) as $row) {
                    if (isset($all[$row->id])) {
                        throw new JournalException('Цикл в истории оценки.');
                    }
                    $correctsMarkId = $row->corrects_mark_id;
                    if (! is_string($correctsMarkId) || ! isset($owners[$correctsMarkId])) {
                        throw new JournalException('Цикл в истории оценки.');
                    }
                    $next[$row->id] = $all[$row->id] = $owners[$correctsMarkId];
                }
            }
            $owners = $next;
        }

        return $all;
    }

    public function data(Mark $mark, string $rootId): MarkData
    {
        return new MarkData(id: $mark->id, rootId: $rootId, studentId: $mark->student_id, value: $mark->value, correctsMarkId: $mark->corrects_mark_id);
    }
}
