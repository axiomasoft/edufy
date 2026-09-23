<?php

declare(strict_types=1);

namespace Marketplace\Contracts;

interface LiveConferenceProvider
{
    public function isConfigured(): bool;
}
