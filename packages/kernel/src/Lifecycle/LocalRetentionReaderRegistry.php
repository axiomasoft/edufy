<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Closure;
use LogicException;
use Platform\Contracts\RetentionHoldReader;
use ReflectionFunction;

/** Registration does not instantiate readers or query owner hold facts. */
final class LocalRetentionReaderRegistry implements RetentionReaderRegistrar
{
    private array $readers = [];

    public function __construct(private readonly Closure $allowsClass) {}

    public function register(string $id, string $readerClass, Closure $factory): void
    {
        if (trim($id) === '' || isset($this->readers[$id]) || ($this->allowsClass)($readerClass) !== true
            || ! is_subclass_of($readerClass, RetentionHoldReader::class)) {
            throw new LogicException('Retention reader must be a unique local declaration.');
        }
        $this->readers[$id] = ['class' => $readerClass, 'factory' => $factory];
    }

    public function resolve(string $id): RetentionHoldReader
    {
        $declaration = $this->readers[$id] ?? throw new LogicException('Unknown local retention reader.');
        $reader = ($declaration['factory'])();
        if (! $reader instanceof RetentionHoldReader || ! $reader instanceof $declaration['class']) {
            throw new LogicException('Retention factory returned a different reader.');
        }

        return $reader;
    }

    public function snapshot(): array
    {
        $result = [];
        foreach ($this->readers as $id => $declaration) {
            $reflection = new ReflectionFunction($declaration['factory']);
            $result[$id] = ['class' => $declaration['class'], 'factory' => ['path' => $reflection->getFileName(), 'line' => $reflection->getStartLine()], 'execution_resolved' => false];
        }
        ksort($result);

        return $result;
    }
}
