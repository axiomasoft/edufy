<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Government\Domain\Ministry\Services\SchoolJurisdictionService;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

final class SchoolJurisdictionWriteGuard
{
    public function check(string $sql): void
    {
        if (! preg_match('/\bupdate\b/i', $sql) || ! preg_match('/\borg_schools\b/i', $sql)) {
            return;
        }

        if (! preg_match('/\bministry_id\b/i', $sql)) {
            return;
        }

        $this->assertAllowed();
    }

    public function assertAllowed(): void
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';

            if ($class === SchoolJurisdictionService::class && $frame['function'] === 'transfer') {
                return;
            }

            if (getenv('APP_ENV') === 'testing' && is_a($class, Factory::class, true)) {
                return;
            }
        }

        throw new LogicException('school-ministry-denorm-write-outside-service');
    }
}
