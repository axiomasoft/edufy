<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Platform\Domain\Models\ErasureRequest;

/** @extends Factory<ErasureRequest> */
final class ErasureRequestFactory extends Factory
{
    protected $model = ErasureRequest::class;

    public function definition(): array
    {
        // Субъекты теста передаются явно; существование проверяет внешний ключ.
        return ['id' => (string) Str::uuid7(), 'requested_at' => now(), 'sla_due_at' => now()->addDays(30), 'status' => 'received', 'school_id' => null, 'reports' => []];
    }
}
