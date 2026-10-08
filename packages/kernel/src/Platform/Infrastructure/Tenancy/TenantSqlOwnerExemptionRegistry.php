<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Closure;
use Illuminate\Database\Connection;
use LogicException;
use Platform\Contracts\TenantSqlOwnerExemption;
use Platform\Contracts\TenantSqlOwnerExemptions;

/** Owner-registered exemptions. An empty registry allows nothing. */
final class TenantSqlOwnerExemptionRegistry implements TenantSqlOwnerExemptions
{
    /** @var list<TenantSqlOwnerExemption> */
    private array $exemptions = [];

    private bool $registering = false;

    public function __construct(
        private readonly ?Closure $allowsClass = null,
        private readonly ?Closure $admitRegistration = null,
        private readonly ?Closure $onRegistered = null,
    ) {
        if (($admitRegistration === null) !== ($onRegistered === null)) {
            throw new LogicException('SQL admission and publication must be configured together.');
        }
    }

    public function register(TenantSqlOwnerExemption $exemption): void
    {
        $class = $exemption::class;
        if (isset($this->exemptions[$class])) {
            throw new LogicException('SQL exemption must be a unique selected-owner class.');
        }
        if ($this->registering) {
            throw new LogicException('SQL exemption registration reentry.');
        }
        $this->registering = true;
        try {
            if ($this->allowsClass === null || ($this->allowsClass)($class) !== true) {
                throw new LogicException('SQL exemption must be a unique selected-owner class.');
            }
            $descriptor = $this->admitRegistration === null ? null : ($this->admitRegistration)($class);
            $this->exemptions[$class] = $exemption;
            try {
                if ($this->onRegistered !== null) {
                    ($this->onRegistered)($this, $descriptor);
                }
            } catch (\Throwable $exception) {
                unset($this->exemptions[$class]);
                throw $exception;
            }
        } finally {
            $this->registering = false;
        }
    }

    /** Never calls exemptions, some of whose execution methods query owner data. */
    public function snapshot(): array
    {
        $classes = array_keys($this->exemptions);
        sort($classes);

        return $classes;
    }

    public function bypassesStatement(string $sql): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesStatement(sql: $sql)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesPlatformRead(sql: $sql, frames: $frames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSelect(string $table, array $frames): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesSelect(table: $table, frames: $frames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection)) {
                return true;
            }
        }

        return false;
    }
}
