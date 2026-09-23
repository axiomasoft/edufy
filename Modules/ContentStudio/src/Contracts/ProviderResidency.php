<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

enum ProviderResidency: string
{
    case Ru = 'ru';
    case Foreign = 'foreign';
}
