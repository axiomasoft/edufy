<?php

declare(strict_types=1);

namespace Messenger\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Messenger\Contracts\ChannelKind;
use Messenger\Database\Factories\ChannelMetaFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $chatom_channel_ref
 * @property string|null $school_id
 * @property ChannelKind $kind
 * @property string|null $class_id
 * @property string|null $class_subject_id
 * @property string|null $club_id
 * @property string|null $provisioned_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'provisioned_by')]
#[Table(name: 'msg_channel_meta')]
final class ChannelMeta extends Model
{
    /** @use HasFactory<ChannelMetaFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'kind' => ChannelKind::class,
        ];
    }

    protected static function newFactory(): ChannelMetaFactory
    {
        return ChannelMetaFactory::new();
    }
}
