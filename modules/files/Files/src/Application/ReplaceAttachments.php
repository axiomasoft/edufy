<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Application\Binding\BindingLocks;
use Files\Contracts\ReplaceAttachments as ReplaceAttachmentsContract;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReplaceAttachments implements ReplaceAttachmentsContract
{
    public function __construct(private AttachFile $attach) {}

    /** @param array<array-key, mixed> $fileIds */
    public function replace(string $attachableType, string $attachableId, array $fileIds, ?string $ownerService = null, ?string $purpose = null, ?int $expectedRevision = null): void
    {
        if (! Str::isUuid($attachableId)) {
            throw new LogicException('Замена вложений требует UUID носителя.');
        }
        $ids = [];
        foreach ($fileIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Вложения должны содержать UUID.');
            }
            $ids[] = $id;
        }
        DB::transaction(function () use ($attachableType, $attachableId, $ids, $ownerService, $purpose, $expectedRevision): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['files:replace:'.$attachableType.':'.$attachableId]);
            $ids = array_values(array_unique($ids));
            /** @var list<string> $oldIds */
            $oldIds = File::query()->where('attachable_type', $attachableType)->where('attachable_id', $attachableId)->pluck('id')->all();
            $lockIds = array_values(array_unique([...$oldIds, ...$ids]));
            sort($lockIds);
            BindingLocks::acquire($lockIds);
            $files = $lockIds === []
                ? collect()
                : File::query()->whereIn(column: 'id', values: $lockIds)->orderBy('id')->get()->keyBy('id');
            foreach ($ids as $id) {
                $file = $files->get($id) ?? throw new LogicException('Вложение отсутствует или находится в чужом tenant.');
                $boundId = $file->getAttribute('attachable_id');
                $boundType = $file->getAttribute('attachable_type');
                if ($boundId !== null && ($boundType !== $attachableType || $boundId !== $attachableId)) {
                    throw new LogicException('Вложение принадлежит другому носителю.');
                }
            }
            if ($oldIds !== []) {
                File::query()->where('attachable_type', $attachableType)->where('attachable_id', $attachableId)->update(['attachable_type' => null, 'attachable_id' => null]);
            }
            foreach ($ids as $id) {
                $this->attach->attachFor(
                    fileId: $id,
                    attachableType: $attachableType,
                    attachableId: $attachableId,
                    ownerService: $ownerService,
                    purpose: $purpose,
                    expectedRevision: $expectedRevision,
                );
            }
        });
    }
}
