<?php

declare(strict_types=1);

namespace Messenger\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Messenger\Domain\Models\ModerationRecord;

/** @extends Factory<ModerationRecord> */
final class ModerationRecordFactory extends Factory
{
    protected $model = ModerationRecord::class;

    public function definition(): array
    {
        return [
            'chatom_message_ref' => 'msg-ref',
            'status' => 'flagged',
        ];
    }
}
