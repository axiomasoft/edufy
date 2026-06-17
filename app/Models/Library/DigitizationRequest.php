<?php

declare(strict_types=1);

namespace App\Models\Library;

use App\Enums\Library\DigitizationRequestStatus;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Organization\Region;
use App\Models\User\User;
use Database\Factories\Library\DigitizationRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Заявка на оцифровку учебника, которого ещё нет в системе. Формальный процесс вместо
 * рантайм-анализа произвольного учебника: модератор одобряет, заявка уходит в конвейер,
 * по завершении создаётся материал (processed_material_id).
 */
#[Table(name: 'lib_digitization_requests')]
#[Fillable([
    'requested_by', 'discipline_id', 'title', 'author', 'publisher', 'edition_year',
    'region_id', 'uploaded_file_url', 'status', 'review_comment', 'processed_material_id',
])]
final class DigitizationRequest extends Model
{
    /** @use HasFactory<DigitizationRequestFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DigitizationRequestStatus::class,
            'edition_year' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Материал, созданный по завершении оцифровки.
     *
     * @return BelongsTo<Material, $this>
     */
    public function processedMaterial(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'processed_material_id');
    }
}
