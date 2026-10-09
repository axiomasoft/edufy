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
    private int $sequence = 0;

    public function __construct(private readonly object $key, private readonly RuntimeApplication $app,
        private readonly SourceDIAdmission $source) {}

    private function writer(object $key): void
    {
        if ($key !== $this->key) {
            throw new \LogicException('Binding admission writer mismatch.');
        }
    }

    public function prepareRegistration(object $key, RegistrationScope $scope, mixed $abstract, mixed $concrete,
        string $lifetime, array $callWitness): object
    {
        $this->writer($key);
        $this->checkTables($this->app->getBindings());
        if (! is_string($abstract) || (! is_string($concrete) && ! $concrete instanceof Closure && $concrete !== null)) {
            $this->source->deny('binding_grammar_not_admitted_v1');
        }
        $matches = [];
        foreach ($this->source->recipes() as $recipe) {
            $provider = $recipe['provider'];
            if (isset($this->app->selection->receipt['composition']['records'][$provider])) {
                $provider = $this->app->selection->receipt['composition']['records'][$provider]['target'];
            }
            $phase = $recipe['phase'] === 'provider_register' ? 'register' : $recipe['phase'];
            if ($recipe['abstract'] === $abstract && $recipe['lifetime'] === $lifetime
                && $provider === $scope->current() && $phase === $scope->phase()
                && $recipe['api'] === $callWitness['api']
                && ($recipe['concrete_kind'] === 'closure' ? $concrete instanceof Closure
                    : ($concrete ?? $abstract) === $recipe['concrete'])) {
                $matches[] = $recipe;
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
                $this->ledger[$abstract] = ['recipe' => $reservation['recipe'], 'closure' => $originalClosure];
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
            if ($bindings[$abstract]['concrete'] !== $entry['closure']
                || $bindings[$abstract]['shared'] !== ($entry['recipe']['lifetime'] !== 'transient')) {
                $this->source->deny('binding_table_identity_mismatch');
            }
        }
    }

    public function enterResolution(object $key, string $canonicalAbstract, array $parameterFrame): object
    {
        $this->writer($key);
        $this->checkTables($this->app->getBindings());
        $frame = (object) ['sequence' => ++$this->sequence, 'abstract' => $canonicalAbstract,
            'closure' => $this->ledger[$canonicalAbstract]['closure'] ?? null, 'consumed' => false];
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
        $claim = new \stdClass;
        $this->claims[] = $claim;
        return $claim;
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
