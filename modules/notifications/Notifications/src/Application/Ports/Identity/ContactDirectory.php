<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

/** Consumer port for identity.contacts.resolve. The answer has no profile fields. */
interface ContactDirectory
{
    /**
     * @param  list<string>  $accountIds
     * @return array{contacts: list<array<string, mixed>>, refusals: list<array<string, mixed>>}
     */
    public function resolve(array $accountIds, string $purpose): array;
}
