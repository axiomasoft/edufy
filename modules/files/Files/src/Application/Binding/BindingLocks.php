<?php

declare(strict_types=1);

namespace Files\Application\Binding;

use Files\Domain\Models\Binding;
use Files\Domain\Models\File;
use Files\Domain\Models\ScanVerdict;
use Illuminate\Support\Facades\DB;

/**
 * Lock order shared with files.commit_binding_v1: file versions, scan rows, binding rows, prepared rows.
 * FOR UPDATE conflicts with a non-key verdict change. FOR KEY SHARE does not.
 * att_files goes through the model so the tenant predicate stays on the statement.
 */
final class BindingLocks
{
    /** @param list<string> $fileVersionIds */
    public static function acquire(array $fileVersionIds): void
    {
        $ids = array_values(array_unique($fileVersionIds));
        sort($ids, SORT_STRING);
        if ($ids === []) {
            return;
        }
        File::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        ScanVerdict::query()->whereIn('file_version_id', $ids)->orderBy('file_version_id')->orderBy('id')->lockForUpdate()->get(['id']);
        Binding::query()->whereIn('file_version_id', $ids)->orderBy('file_version_id')->orderBy('id')->lockForUpdate()->get(['id']);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        DB::select(
            'select p.id from att_prepared_attachments p where p.id in (select prepared_id from att_prepared_attachment_files where file_version_id in ('.$marks.')) order by p.id for update',
            $ids,
        );
    }
}
