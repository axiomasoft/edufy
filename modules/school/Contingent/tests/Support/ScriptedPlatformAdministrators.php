<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Infrastructure\Identity\CanonicalAccountReader;

/**
 * the Identity owner has no identity.account_reader.is_platform_administrator handler yet, so production fails
 * closed (CanonicalAccountReader). Tests of the platform fallback script that owner answer; account existence stays
 * the real K1 path.
 */
final readonly class ScriptedPlatformAdministrators implements AccountReader
{
    /** @param list<string> $administrators */
    private function __construct(private CanonicalAccountReader $accounts, private array $administrators) {}

    public static function bind(string ...$administrators): void
    {
        app()->instance(AccountReader::class, new self(app(CanonicalAccountReader::class), array_values($administrators)));
    }

    public function notificationRecipientIds(array $userIds): array
    {
        return $this->accounts->notificationRecipientIds($userIds);
    }

    public function exists(string $userId): bool
    {
        return $this->accounts->exists($userId);
    }

    public function prefetch(array $userIds): void {}

    public function isPlatformAdministrator(string $userId): bool
    {
        return in_array($userId, $this->administrators, true);
    }
}
