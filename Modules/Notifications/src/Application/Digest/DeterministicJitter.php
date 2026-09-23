<?php

declare(strict_types=1);

namespace Notifications\Application\Digest;

final class DeterministicJitter
{
    public function minutes(string $userId, int $maximum): int
    {
        if ($maximum < 0) {
            throw new \InvalidArgumentException('Максимальный jitter не может быть отрицательным.');
        }

        if ($maximum === 0) {
            return 0;
        }

        return hexdec(substr(hash('sha256', $userId), 0, 8)) % ($maximum + 1);
    }
}
