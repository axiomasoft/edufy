<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Platform\ErasureReviewSource;
use Illuminate\Support\Str;

/** Explicit Platform owner facts for isolated AI artifact tests; no lifecycle execution or foreign table. */
final class ErasureRequests implements ErasureReviewSource
{
    private array $requests = [];

    public static function bind(): self
    {
        $facts = new self;
        app()->instance(ErasureReviewSource::class, $facts);

        return $facts;
    }

    public function request(string $studentId): void
    {
        $this->requests[$studentId][] = ['id' => (string) Str::uuid7(), 'requested_at' => now()->toAtomString()];
    }

    public function requests(string $studentId): array
    {
        return $this->requests[$studentId] ?? [];
    }
}
