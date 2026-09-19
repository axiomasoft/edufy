<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

interface KbResolverPort
{
    public function resolve(string $topicId, KbContext $context): KbResolution;
}
