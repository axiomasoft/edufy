<?php

declare(strict_types=1);

namespace Messenger\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Messenger\Database\Factories\MessagePolicyFactory;
use Messenger\Domain\Enums\MessagePermission;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string $actor_role
 * @property string $target_role
 * @property MessagePermission $permission
 * @property int|null $min_target_age
 * @property string|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'msg_policies')]
final class MessagePolicy extends Model
{
    /** @use HasFactory<MessagePolicyFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'permission' => MessagePermission::class,
        ];
    }

    protected static function newFactory(): MessagePolicyFactory
    {
        return MessagePolicyFactory::new();
    }
}
