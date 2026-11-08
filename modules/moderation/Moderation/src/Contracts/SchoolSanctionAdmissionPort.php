<?php

declare(strict_types=1);

namespace Moderation\Contracts;

interface SchoolSanctionAdmissionPort
{
    public function reportTarget(array $payload): ?bool;

    public function reporter(?string $actor, array $payload): void;

    public function expiry(?string $actor, array $subject, array $payload): void;

    public function reviewer(string $authority, string $edge, ?string $actor, array $subject, array $payload): ?bool;
}
