<?php

declare(strict_types=1);

namespace Edufy\Kernel\Settings;

use Closure;
use LogicException;
use Platform\Contracts\SettingsScopeRegistrar;
use ReflectionFunction;

/** Stores owner declarations; hierarchy, locks and authorization are not here. */
final class LocalSettingsScopeRegistry implements SettingsScopeRegistrar
{
    private array $checks = [];

    private array $parents = [];

    public function __construct(private readonly ?Closure $admitRegistration = null) {}

    public function registerScope(string $level, callable $authorize): void
    {
        if (trim($level) === '' || isset($this->checks[$level])) {
            throw new LogicException('Scope declaration must be nonempty and unique.');
        }
        $callback = Closure::fromCallable($authorize);
        $this->admit('scope:'.$level, ['authorize' => $callback]);
        $this->checks[$level] = $callback;
    }

    public function registerParents(string $level, callable $parents): void
    {
        if (trim($level) === '' || isset($this->parents[$level])) {
            throw new LogicException('Parent declaration must be nonempty and unique.');
        }
        $callback = Closure::fromCallable($parents);
        $this->admit('parents:'.$level, ['parents' => $callback]);
        $this->parents[$level] = $callback;
    }

    public function checkFor(string $level): ?Closure
    {
        return $this->checks[$level] ?? null;
    }

    public function parentsFor(string $level): ?Closure
    {
        return $this->parents[$level] ?? null;
    }

    public function snapshot(): array
    {
        $describe = static function (Closure $callback): array {
            $reflection = new ReflectionFunction($callback);

            return ['path' => $reflection->getFileName(), 'line' => $reflection->getStartLine(), 'execution_resolved' => false];
        };
        $checks = array_map($describe, $this->checks);
        $parents = array_map($describe, $this->parents);
        ksort($checks);
        ksort($parents);

        return ['checks' => $checks, 'parents' => $parents];
    }

    private function admit(string $target, array $callbacks): void
    {
        if ($this->admitRegistration === null) {
            throw new LogicException('Settings registration requires an explicit composition record.');
        }
        ($this->admitRegistration)('settings', $target, $callbacks);
    }
}
