<?php

declare(strict_types=1);

namespace Notifications\Contracts;

interface CategoryRegistry
{
    public function definition(NotificationCategory|CategoryKey $category): CategoryDefinition;

    public function assertEmitter(NotificationCategory|CategoryKey $category, string $moduleShort): void;
}
