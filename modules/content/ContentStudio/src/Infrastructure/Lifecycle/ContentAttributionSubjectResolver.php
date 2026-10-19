<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolver;

final readonly class ContentAttributionSubjectResolver implements PersonalDataSubjectResolver
{
    public function key(): string
    {
        return 'content_attribution';
    }
}
