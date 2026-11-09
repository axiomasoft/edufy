<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Closure;
use LogicException;

/**
 * Owner-registered table policies of the tenant SQL guard: carrier rules for exceptional tables and tables whose
 * rows may be platform-wide (school_id IS NULL) next to the current school. An empty registry adds nothing: every
 * school_id table then follows the strict generic rule.
 */
final class TenantSqlCarrierPolicies
{
    /** @var array<string, TenantSqlCarrierRule> table => rule */
    private array $rules = [];

    /** @var array<string, class-string> table => registering owner class */
    private array $nullableSchoolScope = [];

    public function __construct(private readonly ?Closure $allowsClass = null) {}

    public function rule(TenantSqlCarrierRule $rule): void
    {
        $tables = $rule->tables();
        if (! $this->allowed($rule::class) || $tables === []) {
            throw new LogicException('SQL carrier rule must be a selected-owner class with named tables.');
        }
        foreach ($tables as $table) {
            if (! is_string($table) || preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1 || isset($this->rules[$table])) {
                throw new LogicException("SQL carrier rule table '{$table}' must be a unique lower-case table name.");
            }
        }
        foreach ($tables as $table) {
            $this->rules[$table] = $rule;
        }
    }

    /** @param class-string $owner */
    public function nullableSchoolScope(string $owner, string ...$tables): void
    {
        if (! $this->allowed($owner) || $tables === []) {
            throw new LogicException('Nullable school scope requires a selected-owner class and tables.');
        }
        foreach ($tables as $table) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1 || isset($this->nullableSchoolScope[$table])) {
                throw new LogicException("Nullable school scope table '{$table}' must be a unique lower-case table name.");
            }
            $this->nullableSchoolScope[$table] = $owner;
        }
    }

    public function ruleFor(string $table): ?TenantSqlCarrierRule
    {
        return $this->rules[$table] ?? null;
    }

    public function allowsNullableSchoolScope(string $table): bool
    {
        return isset($this->nullableSchoolScope[$table]);
    }

    /** @return array{rules: array<string, class-string>, nullable_school_scope: array<string, class-string>} */
    public function snapshot(): array
    {
        $rules = array_map(static fn (TenantSqlCarrierRule $rule): string => $rule::class, $this->rules);
        ksort($rules);
        $nullable = $this->nullableSchoolScope;
        ksort($nullable);

        return ['rules' => $rules, 'nullable_school_scope' => $nullable];
    }

    private function allowed(string $class): bool
    {
        return $this->allowsClass !== null && ($this->allowsClass)($class) === true;
    }
}
