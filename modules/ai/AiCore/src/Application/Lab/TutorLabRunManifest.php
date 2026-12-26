<?php

declare(strict_types=1);

namespace AiCore\Application\Lab;

use InvalidArgumentException;
use JsonSerializable;

final readonly class TutorLabRunManifest implements JsonSerializable
{
    public const FREE_SCENARIOS = ['S01', 'S02', 'S03', 'S04', 'S05', 'S06', 'S07', 'S10', 'S11', 'S17'];

    public const FREE_ENVIRONMENTS = ['L0', 'L1', 'L2'];

    public const SCENARIOS = ['S01', 'S02', 'S03', 'S04', 'S05', 'S06', 'S07', 'S08', 'S09',
        'S10', 'S11', 'S12', 'S13', 'S14', 'S15', 'S16', 'S17', 'S18'];

    public const ENVIRONMENTS = [...self::FREE_ENVIRONMENTS, 'L3', 'L4', 'L5', 'L6'];

    /** @var array<string, 'real'|'stub'|'unavailable'> */
    public array $adapterBindings;

    /**
     * @param  array<array-key, string>  $adapterBindings
     * @param  array<string, int>  $counters
     * @param  list<string>  $revocations
     * @param  list<string>  $checks
     */
    public function __construct(
        public string $scenarioId,
        public int $seed,
        public string $profileRevision,
        public string $testEnvironment,
        array $adapterBindings,
        public array $counters,
        public array $revocations,
        public array $checks = [],
    ) {
        if (! in_array($scenarioId, self::SCENARIOS, true) || ! in_array($testEnvironment, self::ENVIRONMENTS, true)
            || $profileRevision === '' || $adapterBindings === []) {
            throw new InvalidArgumentException('TUTOR_LAB_INVALID_RUN');
        }
        $bindings = [];
        foreach ($adapterBindings as $port => $binding) {
            if (! is_string($port) || $port === '' || ! in_array($binding, ['real', 'stub', 'unavailable'], true)) {
                throw new InvalidArgumentException('TUTOR_LAB_INVALID_BINDING');
            }
            $bindings[$port] = $binding;
        }
        $this->adapterBindings = $bindings;
        foreach (['deliveries', 'turns', 'provider_calls', 'responses', 'debits', 'visible_messages'] as $name) {
            if (! is_int($counters[$name] ?? null) || $counters[$name] < 0) {
                throw new InvalidArgumentException('TUTOR_LAB_INVALID_COUNTER');
            }
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'schema' => 'tutor_lab_run_manifest.v1',
            'scenario_id' => $this->scenarioId,
            'seed' => $this->seed,
            'profile_revision' => $this->profileRevision,
            'test_environment' => $this->testEnvironment,
            'adapter_bindings' => $this->adapterBindings,
            'counters' => $this->counters,
            'revocations' => $this->revocations,
            'checks' => $this->checks,
        ];
    }
}
