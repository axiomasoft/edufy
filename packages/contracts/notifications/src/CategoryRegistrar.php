<?php

declare(strict_types=1);

namespace Notifications\Contracts;

interface CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void;
}
