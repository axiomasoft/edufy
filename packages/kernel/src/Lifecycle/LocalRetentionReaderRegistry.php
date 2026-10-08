<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Closure;
use LogicException;
use Platform\Contracts\RetentionHoldReader;

/** Admission authenticates declarations before any reader lookup or invocation. */
final class LocalRetentionReaderRegistry implements RetentionReaderRegistrar
{
    private array $readers = [];

    public function __construct(private readonly Closure $allowsClass, private readonly ?Closure $admitFactory = null) {}

    public function register(string $id, string $readerClass, Closure $factory): void
    {
        if (trim($id) === '' || isset($this->readers[$id])) {
            throw new LogicException('Retention reader must be a unique local declaration.');
        }
        if ($this->admitFactory === null) {
            throw new LogicException('Retention factory admission is required.');
        }
        $descriptor = ($this->admitFactory)($id, $readerClass, $factory, null);
        if (($this->allowsClass)($readerClass) !== true || ! is_subclass_of($readerClass, RetentionHoldReader::class)) {
            throw new LogicException('Retention reader must be a local reader subtype.');
        }
        $this->readers[$id] = ['class' => $readerClass, 'factory' => $factory, 'descriptor' => $descriptor];
    }

    public function resolve(string $id): RetentionHoldReader
    {
        $declaration = $this->readers[$id] ?? throw new LogicException('Unknown local retention reader.');
        ($this->admitFactory)($id, $declaration['class'], $declaration['factory'], $declaration['descriptor']);
        if (($this->allowsClass)($declaration['class']) !== true || ! is_subclass_of($declaration['class'], RetentionHoldReader::class)) {
            throw new LogicException('Retention reader authority changed.');
        }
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
            $result[$id] = ['class' => $declaration['class'], 'factory' => $declaration['descriptor']['factory'], 'execution_resolved' => false];
        }
        ksort($result);

        return $result;
    }
}
