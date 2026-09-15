<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Contracts\ReplaceAttachments;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReplaceAttachmentsAction implements ReplaceAttachments
{
    public function __construct(private AttachableRegistry $registry, private AttachFile $attach) {}

    /** @param array<array-key, mixed> $fileIds */
    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        if (! $this->registry->has($attachableType) || ! Str::isUuid($attachableId)) {
            throw new LogicException('Замена вложений требует зарегистрированный носитель и UUID.');
        }
        $ids = [];
        foreach ($fileIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Вложения должны содержать UUID.');
            }
            $ids[] = $id;
        }
        DB::transaction(function () use ($attachableType, $attachableId, $ids): void {
            // All replacements of this morph share a mutex, including empty sets.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['files:replace:'.$attachableType.':'.$attachableId]);
            $ids = array_values(array_unique($ids));
            /** @var list<string> $oldIds UUID primary keys from the owner table. */
            $oldIds = File::query()->where('attachable_type', $attachableType)->where('attachable_id', $attachableId)->pluck('id')->all();
            $lockIds = array_values(array_unique([...$oldIds, ...$ids]));
            sort($lockIds);
            $files = File::query()->whereIn(column: 'id', values: $lockIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($ids as $id) {
                $file = $files->get($id) ?? throw new LogicException('Вложение отсутствует или находится в чужом tenant.');
                $boundId = $file->getAttribute('attachable_id');
                $boundType = $file->getAttribute('attachable_type');
                $uploader = $file->getAttribute('uploaded_by');
                if ($boundId !== null && ($boundType !== $attachableType || $boundId !== $attachableId)) {
                    throw new LogicException('Вложение принадлежит другому носителю.');
                }
                // Evaluate the target owner's policy using the uploader, before rebinding.
                // Thus an unattached same-school scan from a third party is also rejected.
                $target = clone $file;
                $target->forceFill(['attachable_type' => $attachableType, 'attachable_id' => $attachableId]);
                $authorize = [$this->registry->visibilityFor($attachableType), 'canAttach'];
                // Dynamic owner callbacks do not declare shared parameter names.
                if (! is_string($uploader) || ! is_callable($authorize)
                    || $authorize($target, $uploader) !== true) {
                    throw new LogicException('Загрузивший не имеет права прикреплять скан к целевой заявке.');
                }
            }
            File::query()->where('attachable_type', $attachableType)->where('attachable_id', $attachableId)->update(['attachable_type' => null, 'attachable_id' => null]);
            foreach ($ids as $id) {
                $this->attach->attach(fileId: $id, attachableType: $attachableType, attachableId: $attachableId);
            }
        });
    }
}
