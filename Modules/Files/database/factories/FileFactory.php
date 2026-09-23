<?php

declare(strict_types=1);

namespace Files\Database\Factories;

use Files\Contracts\AttachmentKind;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<File> */
final class FileFactory extends Factory
{
    protected $model = File::class;

    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'uploaded_by' => User::factory(),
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
