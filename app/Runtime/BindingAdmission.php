<?php

declare(strict_types=1);

namespace App\Runtime;

use Closure;

/** Captured object identities and one-shot permits are deliberately not serializable. */
final class BindingAdmission
{
    private array $ledger = [];
    private array $reservations = [];
    private array $frames = [];
    private array $claims = [];
    private array $instances = [];
    private array $aliases = [];
    private int $sequence = 0;
    private ?\WeakMap $producedObjects = null;

    public function __construct(private readonly object $key, private readonly RuntimeApplication $app,
        private readonly SourceDIAdmission $source, private readonly RecordBindingAdmission $records) {}

    private function writer(object $key): void
    {
        if ($key !== $this->key) {
            throw new \LogicException('Binding admission writer mismatch.');
        }
    }

    public function prepareRegistration(object $key, RegistrationScope $scope, mixed $abstract, mixed $concrete,
        string $lifetime, array $callWitness, ?object $origin = null, ?string $phase = null): object
    {
        $this->writer($key);
        $this->checkTables($this->app->getBindings());
        foreach ($this->frames as $frame) {
            if ($frame->consumed && ($this->ledger[$frame->abstract]['kind'] ?? null) === 'source_value') {
                $this->source->deny('source_value_cannot_register_factory');
            }
        }
        if (! is_string($abstract) || (! is_string($concrete) && ! $concrete instanceof Closure && $concrete !== null)) {
            $this->source->deny('binding_grammar_not_admitted_v1');
        }
        $matches = [];
        foreach ($this->source->recipes() as $recipe) {
            $provider = $recipe['provider'];
            if (isset($this->app->selection->receipt['composition']['records'][$provider])) {
                $provider = $this->app->selection->receipt['composition']['records'][$provider]['target'];
            }
            $recipePhase = $recipe['phase'] === 'provider_register' ? 'register' : $recipe['phase'];
            if ($recipe['abstract'] === $abstract && $recipe['lifetime'] === $lifetime
                && $provider === $scope->current() && $recipePhase === $scope->phase()
                && $recipe['api'] === $callWitness['api']
                && ($recipe['concrete_kind'] === 'closure' ? $concrete instanceof Closure
                    : ($concrete ?? $abstract) === $recipe['concrete'])) {
                $matches[] = $recipe;
            }
        }
        if ($matches === [] && $origin !== null && $phase !== null) {
            $record = $this->records->match($callWitness['api'], $abstract, $concrete, $lifetime, $origin, $phase, $callWitness);
            if ($record !== null) {
                $prior = $this->ledger[$abstract] ?? null;
                if ($this->app->resolved($abstract) || isset($this->reservations[$abstract])
                    || ($prior !== null && (($prior['kind'] ?? null) !== 'source_record'
                        || ($prior['record']['replacement_id'] ?? null) !== $record['record']['id']))) {
                    $this->source->deny('source_record_replacement_not_admitted');
                }
                $ticket = new \stdClass;
                $this->reservations[$abstract] = ['ticket' => $ticket, 'kind' => 'source_record', 'metadata' => $record,
                    'lifetime' => $lifetime, 'concrete' => $concrete];
                return $ticket;
            }
        }
        if (count($matches) !== 1) {
            $this->source->deny('binding_recipe_not_admitted');
        }
        $recipe = $matches[0];
        $this->source->witness($recipe['source'], $recipe['call_span'], $callWitness);
        if ($concrete instanceof Closure) {
            $reflection = new \ReflectionFunction($concrete);
            $witness = $recipe['closure_witness'];
            $parameters = array_map(static fn (\ReflectionParameter $p): array => ['name' => $p->getName(), 'ordinal' => $p->getPosition(),
                'variadic' => $p->isVariadic(), 'by_reference' => $p->isPassedByReference()], $reflection->getParameters());
            $expectedParameters = array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['name', 'ordinal', 'variadic', 'by_reference'])), $witness['parameters'] ?? []);
            $captures = array_keys($reflection->getStaticVariables());
            $expectedCaptures = array_column($witness['captures'] ?? [], 'name');
            sort($captures); sort($expectedCaptures);
            if ($parameters !== $expectedParameters || $captures !== $expectedCaptures) {
                $this->source->deny('binding_closure_parameters_or_captures_mismatch');
            }

            if (! is_array($witness) || $this->source->relative($reflection->getFileName()) !== $recipe['source']['path']
                || $reflection->getStartLine() !== $witness['start_line'] || $reflection->getEndLine() !== $witness['end_line']) {
                $this->source->deny('binding_closure_witness_mismatch');
            }
        }
        $prior = $this->ledger[$abstract] ?? null;
        if (($prior['recipe']['id'] ?? null) !== $recipe['replaces'] || isset($this->reservations[$abstract])
            || $this->app->resolved($abstract)) {
            $this->source->deny('binding_replacement_not_admitted');
        }
        $ticket = new \stdClass;
        $this->reservations[$abstract] = ['ticket' => $ticket, 'recipe' => $recipe, 'concrete' => $concrete];
        return $ticket;
    }

    public function relay(object $key, object $ticket, mixed $abstract, mixed $concrete, string $callerSymbol, array $caller): void
    {
        $this->writer($key);
        $reservation = $this->reservations[$abstract] ?? null;
        if ($reservation === null || $reservation['ticket'] !== $ticket || $reservation['concrete'] !== $concrete) {
            $this->source->deny('binding_relay_ticket_mismatch');
        }
        if (($reservation['kind'] ?? null) === 'source_record') {
            $literal = match ($callerSymbol) {
                'Illuminate\\Container\\Container::singleton' => '$this->bind($abstract, $concrete, true)',
                'Illuminate\\Container\\Container::scoped' => '$this->singleton($abstract, $concrete)',
                default => null,
            };
            if ($literal === null || ($callerSymbol === 'Illuminate\\Container\\Container::scoped' && $reservation['lifetime'] !== 'scoped')
                || ($callerSymbol === 'Illuminate\\Container\\Container::singleton' && $reservation['lifetime'] === 'transient')) {
                $this->source->deny('source_record_parent_relay_not_admitted');
            }
            $this->source->sourceCall($callerSymbol, $literal, $caller);
            return;
        }
        $matches = array_values(array_filter($reservation['recipe']['relay_sites'], static fn (array $site): bool => $site['symbol'] === $callerSymbol));
        if (count($matches) !== 1) { $this->source->deny('binding_relay_source_not_admitted'); }
        $site = $matches[0];
        $this->source->witness(['path' => $site['path'], 'sha256' => $site['sha256']], $site['byte_span'], $caller);
    }

    public function commitRegistration(object $key, object $ticket, Closure $originalClosure): void
    {
        $this->writer($key);
        foreach ($this->reservations as $abstract => $reservation) {
            if ($reservation['ticket'] === $ticket) {
                $this->ledger[$abstract] = ($reservation['kind'] ?? null) === 'source_record'
                    ? ['kind' => 'source_record', ...$reservation['metadata'], 'lifetime' => $reservation['lifetime'], 'closure' => $originalClosure]
                    : ['kind' => 'recipe', 'recipe' => $reservation['recipe'], 'closure' => $originalClosure];
                unset($this->reservations[$abstract]);
                return;
            }
        }
        throw new \LogicException('Unknown binding registration ticket.');
    }

    public function abortRegistration(object $key, object $ticket): void
    {
        $this->writer($key);
        foreach ($this->reservations as $abstract => $reservation) {
            if ($reservation['ticket'] === $ticket) {
                unset($this->reservations[$abstract]);
                return;
            }
        }
    }

    public function checkTables(array $bindings): void
    {
        if (array_keys($bindings) !== array_keys($this->ledger)) {
            $this->source->deny('binding_table_keys_mismatch');
        }
        foreach ($this->ledger as $abstract => $entry) {
            if (! is_array($bindings[$abstract]) || array_keys($bindings[$abstract]) !== ['concrete', 'shared']
                || $bindings[$abstract]['concrete'] !== $entry['closure']
                || $bindings[$abstract]['shared'] !== ($entry['kind'] !== 'source_value' && ($entry['lifetime'] ?? $entry['recipe']['lifetime']) !== 'transient')) {
                $this->source->deny('binding_table_identity_mismatch');
            }
        }
    }

    public function checkState(array $instances, array $aliases): void
    {
        if ($instances !== $this->instances) { $this->source->deny('instance_table_identity_mismatch'); }
        if ($aliases !== $this->aliases) { $this->source->deny('alias_table_identity_mismatch'); }
    }

    public function suppliedInstance(object $key, string $abstract, mixed $value): void
    {
        $this->writer($key);
        $this->instances[$abstract] = $value;
        unset($this->aliases[$abstract]);
    }

    public function forgetInstances(object $key, array $abstracts): void
    {
        $this->writer($key);
        foreach ($abstracts as $abstract) { unset($this->instances[$abstract]); }
    }

    public function aliasGraph(array $graph, string $abstract): string
    {
        $seen = [];
        while (isset($graph[$abstract])) {
            if (isset($seen[$abstract]) || ! is_string($graph[$abstract])) { $this->source->deny('alias_cycle_not_admitted'); }
            $seen[$abstract] = true;
            $abstract = $graph[$abstract];
        }
        return $abstract;
    }

    public function prepareAlias(string $abstract, string $alias): void
    {
        $proposed = $this->aliases;
        $proposed[$alias] = $abstract;
        foreach (array_keys($proposed) as $name) { $this->aliasGraph($proposed, $name); }
        foreach (array_keys($this->aliases) as $name) {
            $prior = $this->aliasGraph($this->aliases, $name);
            if ($this->has($prior) && $this->aliasGraph($proposed, $name) !== $prior) {
                $this->source->deny('binding_alias_retarget_not_admitted');
            }
        }
    }

    public function commitAlias(object $key, string $abstract, string $alias): void
    {
        $this->writer($key);
        $this->aliases[$alias] = $abstract;
    }

    public function producedValue(object $key, object $frame, mixed $value): void
    {
        $this->writer($key);
        if ($this->currentFrame() !== $frame) { throw new \LogicException('Binding produced value frame mismatch.'); }
        $entry = $this->ledger[$frame->abstract] ?? null;
        if (($entry['kind'] ?? null) === 'source_value' && $value !== $entry['value']) {
            $this->source->deny('source_value_result_mismatch');
        }
        if (is_object($value) && in_array($entry['kind'] ?? null, ['recipe', 'source_record'], true) && $frame->consumed) {
            $this->producedObjects ??= new \WeakMap;
            $this->producedObjects[$value] = $entry['kind'] === 'recipe' ? $entry['recipe'] : ['id' => $entry['record']['id'], 'kind' => 'source_record'];
        }
        $frame->produced = true;
        $frame->value = $value;
    }

    public function captureParentCache(object $key, object $frame, mixed $value, array $instances): void
    {
        $this->writer($key);
        if ($this->currentFrame() !== $frame) { throw new \LogicException('Binding cache frame mismatch.'); }
        $expected = $this->instances;
        if ($frame->produced && $frame->value === $value && array_key_exists($frame->abstract, $instances)
            && $instances[$frame->abstract] === $value && ! array_key_exists($frame->abstract, $expected)) {
            $expected[$frame->abstract] = $value;
        }
        if ($instances !== $expected) { $this->source->deny('parent_cached_value_provenance_mismatch'); }
        $this->instances = $expected;
    }

    public function enterResolution(object $key, string $canonicalAbstract, array $parameterFrame): object
    {
        $this->writer($key);
        $this->checkTables($this->app->getBindings());
        $frame = (object) ['sequence' => ++$this->sequence, 'abstract' => $canonicalAbstract,
            'closure' => $this->ledger[$canonicalAbstract]['closure'] ?? null, 'consumed' => false,
            'produced' => false, 'value' => null];
        $this->frames[] = $frame;
        return $frame;
    }

    public function leaveResolution(object $key, object $frame): void
    {
        $this->writer($key);
        if (end($this->frames) !== $frame) {
            throw new \LogicException('Binding resolution stack mismatch.');
        }
        array_pop($this->frames);
    }

    public function claimBuild(object $key, ?object $frame, Closure $closure, array $callerWitness): object
    {
        $this->writer($key);
        $this->checkTables($this->app->getBindings());
        if ($frame === null || end($this->frames) !== $frame || $frame->consumed || $frame->closure !== $closure) {
            $this->source->deny('binding_build_permit_unavailable');
        }
        $this->source->guard('resolve_build', $callerWitness);
        $frame->consumed = true;
        $claim = (object) ['frame' => $frame];
        $this->claims[] = $claim;
        return $claim;
    }

    public function activeFactoryRecipe(): ?array
    {
        $frame = $this->currentFrame();
        $entry = $frame === null ? null : ($this->ledger[$frame->abstract] ?? null);
        return $frame !== null && $frame->consumed && $entry !== null && $entry['closure'] === $frame->closure
            && $this->claims !== [] && end($this->claims)->frame === $frame && $entry['kind'] === 'recipe' ? $entry['recipe'] : null;
    }

    public function assertCallable(Closure $callback): void
    {
        foreach ($this->ledger as $entry) {
            if ($this->source->sameClosureSite($entry['closure'], $callback)) { $this->source->deny('private_binding_direct_call_not_admitted'); }
        }
    }

    public function producedBy(object $value, string $recipe): bool
    {
        return ($this->producedObjects[$value]['id'] ?? null) === $recipe;
    }

    public function sourceValue(object $key, Closure $closure, string $value, array $origin): void
    {
        $this->writer($key);
        if ($this->has('env') || isset($this->instances['env']) || $this->app->resolved('env')) {
            $this->source->deny('source_value_replacement_not_admitted');
        }
        $this->ledger['env'] = ['kind' => 'source_value', 'closure' => $closure, 'value' => $value, 'origin' => $origin];
    }

    public function abortSourceValue(object $key): void
    {
        $this->writer($key);
        if (($this->ledger['env']['kind'] ?? null) === 'source_value') { unset($this->ledger['env']); }
    }

    public function currentFrame(): ?object { return $this->frames[array_key_last($this->frames)] ?? null; }

    public function finishBuild(object $key, object $claim): void
    {
        $this->writer($key);
        if (end($this->claims) !== $claim) {
            throw new \LogicException('Binding build claim stack mismatch.');
        }
        array_pop($this->claims);
    }

    public function has(string $abstract): bool { return isset($this->ledger[$abstract]); }
}
