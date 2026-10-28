<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\LifecycleSchoolDirectory;

/** Serves the id list copied from the latest current acknowledgement. An empty list is not success. */
final class LocalLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        $rows = DB::table('lifecycle_directory_entries')->where('current', true)->limit(2)->get();
        if ($rows->count() !== 1) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'no current acknowledgement');
        }
        // Validate the whole acknowledgement before a caller can act on its first school.
        yield from $this->validatedIds($rows->first()->entry_ids);
    }

    /**
     * Continuations are pinned to the current acknowledgement's identity, not its request-local version.
     * Consumers must buffer all total schools before acting; an unavailable continuation invalidates the traversal.
     *
     * @return array{acknowledgement_id: string, version: int, total: int, school_ids: list<string>, next_offset: ?int}
     */
    public function readPage(?string $acknowledgementId, int $offset, int $limit): array
    {
        if ($offset < 0 || $limit < 1 || $limit > 1000 || ($offset > 0 && $acknowledgementId === null)) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'invalid acknowledgement cursor');
        }
        $rows = DB::table('lifecycle_directory_entries')->where('current', true)->limit(2)->get();
        if ($rows->count() !== 1) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'no unambiguous current acknowledgement');
        }
        $row = $rows->first();
        if ($acknowledgementId !== null && strtolower($acknowledgementId) !== strtolower($row->id)) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'acknowledgement is no longer current');
        }
        $ids = $this->validatedIds($row->entry_ids);
        $total = count($ids);
        if ($offset >= $total) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'acknowledgement offset out of bounds');
        }
        $page = array_slice($ids, $offset, $limit);
        $next = $offset + count($page);

        return [
            'acknowledgement_id' => $row->id,
            'version' => (int) $row->version,
            'total' => $total,
            'school_ids' => $page,
            'next_offset' => $next < $total ? $next : null,
        ];
    }

    /** @return non-empty-list<string> */
    private function validatedIds(mixed $entryIds): array
    {
        $ids = is_array($entryIds) ? $entryIds : json_decode((string) $entryIds, true);
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > 100000) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'empty list is not success');
        }
        foreach ($ids as $id) {
            if (! is_string($id) || $id === '') {
                throw new CapabilityUnavailable('platform.lifecycle_school_directory.read', 'platform', 'empty list is not success');
            }
        }

        return $ids;
    }
}
