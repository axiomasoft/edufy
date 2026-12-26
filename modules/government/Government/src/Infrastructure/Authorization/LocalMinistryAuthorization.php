<?php

declare(strict_types=1);

namespace Government\Infrastructure\Authorization;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Domain\Models\Ministry;
use Throwable;

/**
 * Ministry grants through AzGuard v2 and government tables.
 * A platform-admin flag is not a ministry right. Identity tables are not read.
 * If the AzGuard call throws, the exception text is kept and the check is denied.
 */
final class LocalMinistryAuthorization implements MinistryAuthorization
{
    public ?string $lastException = null;

    public function __construct(private readonly AzGuard $guard) {}

    public function grants(string $userId, string $panelId, string $permission): bool
    {
        if ($panelId !== 'gov') {
            return false;
        }
        try {
            return $this->guard->check(SubjectRef::of('account', $userId), $permission, guard: $panelId);
        } catch (Throwable $e) {
            $this->lastException = $e::class.': '.$e->getMessage();

            return false;
        }
    }

    public function isPlatformAdmin(string $userId): bool
    {
        return false;
    }

    public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
    {
        $ministry = $type === 'ministry' ? Ministry::query()->find($id) : null;
        if (! $ministry instanceof Ministry) {
            $this->lastException = 'ministry scope is not a government row';

            throw new \InvalidArgumentException($this->lastException);
        }
        try {
            return $this->guard->withinScope($ministry, Closure::fromCallable($operation));
        } catch (Throwable $e) {
            $this->lastException = $e::class.': '.$e->getMessage();

            throw $e;
        }
    }
}
