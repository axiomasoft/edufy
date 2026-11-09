<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Interactive;

use AiCore\Contracts\AvatarAdapterCatalog;

/** P14.4 не регистрирует avatar-адаптер: верхние ступени остаются недостижимыми. */
final readonly class NoAvatarAdapterCatalog implements AvatarAdapterCatalog
{
    public function available(): bool
    {
        return false;
    }
}
