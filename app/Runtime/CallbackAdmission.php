<?php

declare(strict_types=1);

namespace App\Runtime;

/** The original callbacks and committed parent tables are private object identities. */
final class CallbackAdmission
{
    private array $tables = [];
    private array $originals = [];
    private ?\WeakMap $dispatcherCallbacks = null;

    public function __construct(private readonly object $key, private readonly SourceDIAdmission $source)
    {
        foreach (['reboundCallbacks', 'beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks',
            'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks',
            'registeredCallbacks', 'bootingCallbacks', 'bootedCallbacks'] as $table) { $this->tables[$table] = []; }
    }

    public function check(array $tables): void
    {
        if ($tables !== $this->tables) { $this->source->deny('callback_table_identity_mismatch'); }
        if ($this->dispatcherCallbacks !== null) {
            foreach ($this->dispatcherCallbacks as $dispatcher => $entries) {
                foreach ($entries as $slot => $entry) {
                    if ((new \ReflectionProperty(\Illuminate\Events\Dispatcher::class, $slot))->getValue($dispatcher) !== $entry['wrapper']) {
                        $this->source->deny('dispatcher_callback_field_identity_mismatch');
                    }
                }
            }
        }
    }

    public function assertCallable(\Closure $callback): void
    {
        $entries = $this->originals;
        if ($this->dispatcherCallbacks !== null) { foreach ($this->dispatcherCallbacks as $callbacks) { array_push($entries, ...array_values($callbacks)); } }
        foreach ($entries as $entry) {
            if ($this->source->sameClosureSite($callback, $entry['original']) || $this->source->sameClosureSite($callback, $entry['wrapper'])) {
                $this->source->deny('private_callback_direct_call_not_admitted');
            }
        }
    }

    public function sealDispatcher(object $key, \Illuminate\Events\Dispatcher $dispatcher, \Closure $factory, \Closure $before): void
    {
        if ($key !== $this->key) { throw new \LogicException('Dispatcher callback writer mismatch.'); }
        if ($dispatcher::class !== \Illuminate\Events\Dispatcher::class || isset($this->dispatcherCallbacks[$dispatcher])) {
            $this->source->deny('dispatcher_factory_value_not_original');
        }
        $this->source->classEntry(\Illuminate\Events\Dispatcher::class);
        $provider = (new \ReflectionFunction($factory))->getClosureThis();
        if (! $provider instanceof \Illuminate\Events\EventServiceProvider) { $this->source->deny('dispatcher_actual_factory_provider_missing'); }
        $entries = [];
        foreach (['queueResolver' => 'setQueueResolver', 'transactionManagerResolver' => 'setTransactionManagerResolver'] as $slot => $api) {
            $original = (new \ReflectionProperty(\Illuminate\Events\Dispatcher::class, $slot))->getValue($dispatcher);
            if (! $original instanceof \Closure || (new \ReflectionFunction($original))->getClosureThis() !== $provider) {
                $this->source->deny('dispatcher_original_callback_receiver_mismatch');
            }
            $origin = $this->source->actualCallbackOrigin($api, null, $original, $provider);
            if ($origin['recipe_id'] !== 'di.base.recipe.03' || $origin['registration_phase'] !== 'active_factory') {
                $this->source->deny('dispatcher_original_callback_recipe_mismatch');
            }
            $wrapper = function (...$arguments) use ($dispatcher, $slot, $original, $before): mixed {
                $before();
                $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 3);
                $method = $slot === 'queueResolver' ? 'resolveQueue' : 'resolveTransactionManager';
                if ($arguments !== [] || ($trace[1]['function'] ?? null) !== 'call_user_func'
                    || ($trace[2]['object'] ?? null) !== $dispatcher || ($trace[2]['function'] ?? null) !== $method
                    || ($this->dispatcherCallbacks[$dispatcher][$slot]['original'] ?? null) !== $original) {
                    $this->source->deny('dispatcher_callback_invocation_origin_mismatch');
                }
                $this->source->sourceCall('Illuminate\\Events\\Dispatcher::'.$method, 'call_user_func($this->'.$slot.')', $trace[1]);
                return $original();
            };
            $entries[$slot] = ['original' => $original, 'wrapper' => $wrapper, 'origin' => $origin];
        }
        $dispatcher->setQueueResolver($entries['queueResolver']['wrapper']);
        $dispatcher->setTransactionManagerResolver($entries['transactionManagerResolver']['wrapper']);
        $this->dispatcherCallbacks ??= new \WeakMap; $this->dispatcherCallbacks[$dispatcher] = $entries;
    }

    public function append(object $key, string $table, ?string $selector, \Closure $original,
        \Closure $wrapper, array $origin): void
    {
        if ($key !== $this->key) { throw new \LogicException('Callback admission writer mismatch.'); }
        if (! array_key_exists($table, $this->tables)) { $this->source->deny('callback_table_not_admitted'); }
        $this->originals[] = ['original' => $original, 'wrapper' => $wrapper, 'origin' => $origin];
        if ($selector === null) { $this->tables[$table][] = $wrapper; }
        else { $this->tables[$table][$selector][] = $wrapper; }
    }
}
