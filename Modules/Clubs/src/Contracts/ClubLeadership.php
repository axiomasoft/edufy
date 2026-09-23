<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool;
}
