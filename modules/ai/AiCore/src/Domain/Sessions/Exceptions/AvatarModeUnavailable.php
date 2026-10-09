<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Exceptions;

use RuntimeException;

final class AvatarModeUnavailable extends RuntimeException
{
    public static function missingAdapter(string $mode): self
    {
        return new self("Режим {$mode} недостижим: avatar-адаптер не зарегистрирован.");
    }
}
