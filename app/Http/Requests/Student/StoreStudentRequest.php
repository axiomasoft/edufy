<?php

declare(strict_types=1);

namespace App\Http\Requests\Student;

use App\Enums\Identity\ParentRelation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Валидация заведения профиля ученика родителем (US-001). Здесь только формат входа;
 * право (роль parent) и владение проверяет контроллер. birth_date валидируется по разумному
 * школьному диапазону 6..18 лет, но в схеме отдельной колонки под дату рождения нет —
 * см. assumptions среза: пока поле служит только воротами валидации, не персистится.
 */
final class StoreStudentRequest extends FormRequest
{
    /**
     * Авторизацию (роль parent) делает контроллер через Gate — здесь только формат.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            // Разумный школьный диапазон: ученику 6..18 лет на момент заведения профиля.
            'birth_date' => ['required', 'date', 'before:'.now()->subYears(6)->toDateString(), 'after:'.now()->subYears(18)->toDateString()],
            'relation' => ['nullable', new Enum(ParentRelation::class)],
            'grade' => ['nullable', 'integer', 'between:1,11'],
            'school_id' => ['nullable', 'uuid', Rule::exists('org_schools', 'id')],
            'region_id' => ['nullable', 'uuid', Rule::exists('org_regions', 'id')],
        ];
    }

    public function studentName(): string
    {
        return $this->string('name')->value();
    }

    public function studentEmail(): string
    {
        return $this->string('email')->value();
    }

    public function relation(): ParentRelation
    {
        $relation = $this->string('relation')->value();

        return $relation === '' ? ParentRelation::Parent : ParentRelation::from($relation);
    }

    public function grade(): ?int
    {
        return $this->has('grade') ? $this->integer('grade') : null;
    }

    public function schoolId(): ?string
    {
        $schoolId = $this->string('school_id')->value();

        return $schoolId === '' ? null : $schoolId;
    }

    public function regionId(): ?string
    {
        $regionId = $this->string('region_id')->value();

        return $regionId === '' ? null : $regionId;
    }
}
