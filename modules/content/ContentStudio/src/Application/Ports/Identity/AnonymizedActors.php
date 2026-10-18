<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Identity;

/** Identity consumer port: find-or-create the anonymized actor account used by content erasure through the owning protocol instead of directly using Identity Application/Users/UserRecordWriter. */
interface AnonymizedActors
{
    public function firstOrCreateByEmail(string $email, string $name): string;
}
