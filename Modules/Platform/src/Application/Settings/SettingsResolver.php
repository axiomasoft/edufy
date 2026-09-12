<?php

declare(strict_types=1);

namespace Platform\Application\Settings;

use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Domain\Settings\SettingsValueValidator;
use Platform\Infrastructure\Settings\CachedSettingsRepository;

/** Своя реализация по D18/D202; паттерн Platform-портов заимствован из research/03-ecosystem-alignment.md §2. */
final readonly class SettingsResolver implements SettingsPort
{
    public function __construct(
        private CachedSettingsRepository $repository,
        private SettingsValueValidator $validator,
        private TenantContext $tenant,
        private SettingsScopeRegistry $scopes,
    ) {}

    public function resolve(string $key, array $scopeIds = []): mixed
    {
        $school = $this->tenant->schoolId();

        if (isset($scopeIds['school'])) {
            $this->tenant->assertSchool($scopeIds['school']);
        } elseif ($school !== null) {
            $scopeIds['school'] = $school;
        }

        $definition = SetDefinition::query()->where('key', $key)->where('is_active', true)->firstOrFail();
        $levels = SetScopeLevel::query()->where('is_active', true)->whereJsonContains('resolvers', 'set')->orderBy('precedence')->get();

        foreach ($levels as $level) {
            if ($level->key !== 'platform' && (! in_array($level->key, $definition->scope_levels, true) || ! isset($scopeIds[$level->key]))) {
                continue;
            }

            $scopeId = $level->key === 'platform' ? null : $scopeIds[$level->key];
            $this->scopes->authorize(level: $level->key, scopeId: $scopeId, tenant: $this->tenant);
            $override = $this->repository->value(key: $key, level: $level, scopeId: $scopeId, scopeIds: $scopeIds);

            if ($override['found']) {
                $this->validator->validate(definition: $definition, value: $override['value']);

                return $override['value'];
            }
        }

        $this->validator->validate(definition: $definition, value: $definition->default_value);

        return $definition->default_value;
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null): void
    {
        if ($level === 'school') {
            $this->tenant->assertSchool($scopeId);
        }

        $this->repository->put(key: $key, level: $level, scopeId: $scopeId, value: $value, updatedBy: $updatedBy);
    }

    public function registerScope(string $level, callable $authorize): void
    {
        $this->scopes->register(level: $level, authorize: $authorize);
    }
}
