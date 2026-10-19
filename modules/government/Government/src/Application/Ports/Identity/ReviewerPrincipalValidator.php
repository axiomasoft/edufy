<?php

declare(strict_types=1);

namespace Government\Application\Ports\Identity;

use Government\Application\Vetting\ReviewerActorContext;
use SensitiveParameter;

/** @internal Current Identity facts for the paired Government and Files reviewer credentials. */
interface ReviewerPrincipalValidator
{
    public function validate(#[SensitiveParameter] ReviewerActorContext $context): array;
}
