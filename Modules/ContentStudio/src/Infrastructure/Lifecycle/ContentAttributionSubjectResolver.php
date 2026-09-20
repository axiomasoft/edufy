<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Lifecycle;

use Platform\Contracts\PersonalDataSubjectResolver;

final readonly class ContentAttributionSubjectResolver implements PersonalDataSubjectResolver
{
    public function key(): string
    {
        return 'content_attribution';
    }
}
