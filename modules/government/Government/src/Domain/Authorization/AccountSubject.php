<?php

declare(strict_types=1);

namespace Government\Domain\Authorization;

use Illuminate\Database\Eloquent\Model;

/** Subject type `account` for AzGuard. This is not an Identity user and it is not queried. */
final class AccountSubject extends Model
{
    protected $table = 'idt_ministry_staff';

    public function getMorphClass(): string
    {
        return 'account';
    }
}
