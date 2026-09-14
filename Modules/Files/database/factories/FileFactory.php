<?php

declare(strict_types=1);

namespace Files\Database\Factories;

use Files\Domain\Enums\AttachmentKind;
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
}
