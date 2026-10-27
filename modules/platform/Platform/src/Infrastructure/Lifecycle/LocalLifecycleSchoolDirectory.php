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
        $row = DB::table('lifecycle_directory_entries')->where('current', true)->orderByDesc('version')->first();
        if ($row === null) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.school_ids', 'platform', 'no current acknowledgement');
        }
        $ids = is_array($row->entry_ids) ? $row->entry_ids : json_decode((string) $row->entry_ids, true);
        if (! is_array($ids) || ! array_is_list($ids) || $ids === []) {
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.school_ids', 'platform', 'empty list is not success');
        }
        foreach ($ids as $id) {
            if (! is_string($id) || $id === '') {
                throw new CapabilityUnavailable('platform.lifecycle_school_directory.school_ids', 'platform', 'empty list is not success');
            }
        }

        // Validate the whole acknowledgement before a caller can act on its first school.
        yield from $ids;
    }
}
