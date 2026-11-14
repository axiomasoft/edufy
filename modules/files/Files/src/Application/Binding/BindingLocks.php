<?php

declare(strict_types=1);

namespace Files\Application\Binding;

use Files\Domain\Models\Binding;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;

/**
 * Lock order shared with files.commit_binding_v1: file versions, binding rows, prepared rows.
 * FOR UPDATE conflicts with a non-key file change. FOR KEY SHARE does not.
 * att_files goes through the model so the tenant predicate stays on the statement.
 * Later locks use only those visible ids, so a foreign file id cannot lock another school.
 */
final class BindingLocks
{
    /** @param list<string> $fileVersionIds */
    public static function acquire(array $fileVersionIds): void
    {
        $ids = [];
        foreach (array_unique($fileVersionIds) as $id) {
            $ids[] = is_string($id) ? strtolower($id) : $id;
        }
        sort($ids, SORT_STRING);
        if ($ids === []) {
            return;
        }
        $present = [];
        foreach (File::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']) as $file) {
            $present[] = strtolower((string) $file->id);
        }
        sort($present, SORT_STRING);
        if ($present === []) {
            return;
        }
        Binding::query()->whereIn('file_version_id', $present)->orderBy('file_version_id')->orderBy('id')->lockForUpdate()->get(['id']);
        PreparedAttachment::query()
            ->whereIn('id', function ($query) use ($present): void {
                $query->select('prepared_id')->from((new PreparedAttachmentFile)->getTable())->whereIn('file_version_id', $present);
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }
}
