<?php

declare(strict_types=1);

namespace Files\Database\Factories;

use Files\Contracts\AttachmentKind;
use Files\Contracts\FileVisibility;
use Files\Domain\Models\File;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<File> */
final class FileFactory extends Factory
{
    protected $model = File::class;

    public function definition(): array
    {
        return [
            'school_id' => (string) Str::uuid7(),
            'uploaded_by' => (string) Str::uuid7(),
            'disk' => 'testing',
            'storage_key' => $this->faker->uuid(),
            'scan_status' => static fn (array $attributes): string =>
                isset($attributes['vaulter_blob_id']) || str_starts_with($attributes['storage_key'], 'cas/')
                    ? 'pending' : 'legacy_grandfathered',
            'original_name' => 'proof.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'kind' => AttachmentKind::Document,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (File $file): void {
            $file->forceFill([
                'visibility' => $file->visibility ?? FileVisibility::Participants,
            ]);
        });
    }
}
