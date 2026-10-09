<?php

declare(strict_types=1);

namespace App\Runtime;

/** The original callbacks and committed parent tables are private object identities. */
final class CallbackAdmission
{
    private array $tables = [];
    private array $originals = [];

    public function __construct(private readonly object $key, private readonly SourceDIAdmission $source)
    {
        foreach (['reboundCallbacks', 'beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks',
            'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks',
            'registeredCallbacks', 'bootingCallbacks', 'bootedCallbacks'] as $table) { $this->tables[$table] = []; }
    }

    public function check(array $tables): void
    {
        if ($tables !== $this->tables) { $this->source->deny('callback_table_identity_mismatch'); }
    }

    public function assertCallable(\Closure $callback): void
    {
        foreach ($this->originals as $entry) {
            if ($this->source->sameClosureSite($callback, $entry['original']) || $this->source->sameClosureSite($callback, $entry['wrapper'])) {
                $this->source->deny('private_callback_direct_call_not_admitted');
            }
        }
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
