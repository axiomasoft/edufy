<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Identity;

/** A2.5 consumer port (identity capability, pending:B2.1): find-or-create the anonymized actor account used by content erasure (replaces Identity Application/Users/UserRecordWriter) */
interface AnonymizedActors
{
    public function firstOrCreateByEmail(string $email, string $name): string;
}
