<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Knowledge;

/** Schedule best-effort invalidation after the local withdrawal transaction commits. */
interface KbWithdrawalCache
{
    public function afterWithdrawal(string $topicId): void;
}
