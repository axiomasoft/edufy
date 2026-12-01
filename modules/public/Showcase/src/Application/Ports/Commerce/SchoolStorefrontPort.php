<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Commerce;

interface SchoolStorefrontPort
{
    /** @return ?array{channel_id: string, items: list<array{id: string, name: string, handle: string, price_minor: ?int, currency: ?string}>} */
    public function catalogForSchool(string $schoolId): ?array;
}
