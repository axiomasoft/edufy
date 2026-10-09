<?php

declare(strict_types=1);

namespace Files\Database\Factories;

use Files\Contracts\AttachmentKind;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanStatus;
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
                'scan_status' => $file->scan_status ?? ScanStatus::Pending,
                'visibility' => $file->visibility ?? FileVisibility::Participants,
            ]);
        });
    }
}
