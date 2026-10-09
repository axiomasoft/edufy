<?php

declare(strict_types=1);

namespace App\Runtime;

use Closure;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Support\ServiceProvider;

/** Selected source records describe data; the application supplies private actual origin frames. */
final readonly class RecordBindingAdmission
{
    public function __construct(private RuntimeApplication $app, private SourceDIAdmission $source) {}

    public function match(string $api, string $abstract, mixed $concrete, string $lifetime,
        object $origin, string $phase, array $caller): ?array
    {
        $matches = [];
        foreach ($this->source->selectedRecords($api === 'alias' ? 'alias' : 'binding') as $record) {
            if (($record['abstract'] ?? $record['class'] ?? null) !== $abstract
                || ($api === 'alias' ? $record['target'] !== $concrete
                    : $this->lifetime($record['lifetime'] ?? '') !== $lifetime)) { continue; }
            if ($api !== 'alias' && ($concrete instanceof Closure ? false
                : ($record['concrete'] ?? null) !== ($concrete ?? $abstract))) { continue; }
            if (($record['provider'] ?? null) !== ($origin instanceof ServiceProvider ? $origin::class : ApplicationBuilder::class)) { continue; }
            foreach ($this->source->bindingRegistrations() as $row) {
                if ($row['api'] !== $api || $row['abstract'] !== $abstract
                    || $row['concrete_kind'] !== ($concrete instanceof Closure ? 'closure' : 'class')
                    || ($concrete instanceof Closure ? ($row['concrete'] ?? null) !== ($record['concrete'] ?? null) : $row['concrete'] !== ($concrete ?? $abstract))) { continue; }
                if (($row['record_id'] ?? null) !== null && $row['record_id'] !== $record['id']) { continue; }
                $sources = [['path' => $row['path'], 'sha256' => $row['sha256'], 'symbol' => $row['enclosing_symbol']], ...$row['relay_sites']];
                $joined = array_filter($sources, static fn (array $source): bool => $source['path'] === $record['source']['path']
                    && $source['sha256'] === $record['source']['sha256']
                    && (! isset($record['source']['symbol']) || ($source['symbol'] ?? null) === $record['source']['symbol']));
                if ($joined === []) { continue; }
                if (! $this->callerMatches($row, $caller)) { continue; }
                $this->actualOrigin($origin, $phase, $row, $caller);
                if ($concrete instanceof Closure) {
                    $this->source->closureWitness($concrete, ['path' => $row['path'], 'sha256' => $row['sha256']], $row['closure_witness']);
                    $reflection = new \ReflectionFunction($concrete);
                    if ($row['concrete'] !== null && ($reflection->getStaticVariables()['concrete'] ?? null) !== $row['concrete']) {
                        $this->source->deny('record_binding_captured_concrete_mismatch');
                    }
                    if (! $reflection->isStatic() && $reflection->getClosureThis() !== $origin) {
                        $this->source->deny('record_binding_actual_closure_receiver_mismatch');
                    }
                    foreach ($reflection->getStaticVariables() as $name => $value) {
                        if (($name === 'app' && $value !== $this->app) || ($name === 'selection' && $value !== $this->app->selection)) {
                            $this->source->deny('record_binding_selected_capture_mismatch');
                        }
                    }
                }
                $matches[$record['id'].':'.$row['path'].':'.implode(':', $row['call_span'])] = ['record' => $record,
                    'registration' => $row, 'origin' => $origin, 'phase' => $phase];
            }
        }
        if (count($matches) > 1) { $this->source->deny('record_binding_registration_ambiguous'); }
        return array_values($matches)[0] ?? null;
    }

    /** Public provider property loops must retain the complete actual literal default map. */
    public function providerProperties(ServiceProvider $provider): void
    {
        if ($provider::class === 'Illuminate\\Foundation\\Providers\\ArtisanServiceProvider') {
            foreach (['commands', 'devCommands'] as $name) {
                $property = new \ReflectionProperty($provider, $name);
                $this->source->classEntry($property->getDeclaringClass()->getName());
                if (! is_array($property->getValue($provider)) || $property->getValue($provider) !== $property->getDefaultValue()) {
                    $this->source->deny('record_command_property_map_identity_mismatch');
                }
            }
        }
        foreach (['bindings' => 'bind', 'singletons' => 'singleton'] as $name => $api) {
            if (! property_exists($provider, $name)) { continue; }
            $property = new \ReflectionProperty($provider, $name);
            $this->source->classEntry($property->getDeclaringClass()->getName());
            $values = $property->getValue($provider);
            if (! $property->isPublic() || ! is_array($values) || $values !== $property->getDefaultValue()) {
                $this->source->deny('record_provider_property_map_identity_mismatch');
            }
            foreach ($values as $abstract => $concrete) {
                $abstract = is_int($abstract) && $api === 'singleton' ? $concrete : $abstract;
                if (! is_string($abstract) || ! is_string($concrete)) { $this->source->deny('record_provider_property_value_not_literal'); }
                $matches = array_filter($this->source->selectedRecords('binding'), fn (array $record): bool => ($record['provider'] ?? null) === $provider::class
                    && ($record['abstract'] ?? null) === $abstract && ($record['concrete'] ?? null) === $concrete
                    && $this->lifetime($record['lifetime'] ?? '') === ($api === 'singleton' ? 'shared' : 'transient')
                    && ($record['source']['symbol'] ?? null) === $property->getDeclaringClass()->getName().'::$'.$name);
                if (count($matches) !== 1) { $this->source->deny('record_provider_property_value_not_selected'); }
            }
        }
    }

    private function callerMatches(array $row, array $caller): bool
    {
        if (($caller['file'] ?? null) !== $this->app->basePath().'/'.$row['path']) { return false; }
        $bytes = file_get_contents($caller['file']);
        $start = substr_count(substr($bytes, 0, $row['call_span'][0]), "\n") + 1;
        $end = substr_count(substr($bytes, 0, $row['call_span'][1]), "\n") + 1;
        return ($caller['line'] ?? 0) >= $start && ($caller['line'] ?? 0) <= $end;
    }

    private function actualOrigin(object $origin, string $phase, array $row, array $caller): void
    {
        if (! in_array($phase, ['register', 'boot', 'builder_init', 'callback'], true)) { $this->source->deny('record_binding_private_phase_missing'); }
        $this->source->witness(['path' => $row['path'], 'sha256' => $row['sha256']], $row['call_span'], $caller);
        $frame = $caller['frame'] ?? [];
        if ($origin instanceof ServiceProvider && $row['enclosing_symbol'] === 'Illuminate\\Foundation\\Application::register') {
            if (($frame['object'] ?? null) !== $this->app || ($frame['function'] ?? null) !== 'register') {
                $this->source->deny('record_binding_property_parent_frame_mismatch');
            }
            $this->providerProperties($origin);
            return;
        }
        if ($row['enclosing_symbol'] === '<file>' && $origin instanceof ApplicationBuilder && $phase === 'builder_init') {
            if (($frame['object'] ?? null) !== null || ! str_starts_with($frame['function'] ?? '', '{closure:')) {
                $this->source->deny('record_binding_bootstrap_frame_mismatch');
            }
            return;
        }
        if (($frame['object'] ?? null) !== $origin) { $this->source->deny('record_binding_actual_source_frame_mismatch'); }
        [$declaring, $method] = explode('::', $row['enclosing_symbol'], 2);
        $reflection = new \ReflectionMethod($origin, $method);
        if ($reflection->getDeclaringClass()->getName() !== $declaring || ($frame['function'] ?? null) !== $method) {
            $this->source->deny('record_binding_declaring_source_frame_mismatch');
        }
        $this->source->classEntry($declaring);
    }

    private function lifetime(string $lifetime): ?string
    {
        return match ($lifetime) { 'bind', 'transient' => 'transient', 'singleton', 'shared' => 'shared', 'scoped' => 'scoped', default => null };
    }
}
