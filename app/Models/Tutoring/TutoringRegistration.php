<?php

declare(strict_types=1);

namespace App\Models\Tutoring;

use App\Enums\Tutoring\RegistrationStatus;
use App\Models\Organization\Region;
use App\Models\User\User;
use Database\Factories\Tutoring\TutoringRegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Репетиторская регистрация: взрослый (родитель/опекун) заводит обучение, отдельно от школьного.
 * subscription_id ссылается на пакетную таблицу subscriptions (bigint id).
 */
#[Table(name: 'tut_registrations')]
#[Fillable(['registrant_id', 'region_id', 'status', 'subscription_id'])]
final class TutoringRegistration extends Model
{
    /** @use HasFactory<TutoringRegistrationFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RegistrationStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function registrant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrant_id');
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return HasMany<TutorStudent, $this>
     */
    public function students(): HasMany
    {
        return $this->hasMany(TutorStudent::class, 'registration_id');
    }
}
