<?php

declare(strict_types=1);

namespace App\Runtime;

final class ContextualAdmission
{
    private array $ledger = [];
    private array $records = [];

    public function __construct(private readonly object $key, private readonly RuntimeApplication $app,
        private readonly SourceDIAdmission $source)
    {
        foreach ($app->composition->records('di_context') as $record) {
            if (($record['selector'] ?? null) !== 'parameter_name' || ($record['lifetime'] ?? null) !== 'invocation'
                || ! is_string($record['parameter'] ?? null) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $record['parameter'])
                || ! is_string($record['capability'] ?? null) || $record['capability'] === '') {
                $source->deny('contextual_record_grammar_invalid');
            }
            foreach (['target_source', 'registration_source'] as $field) {
                $source->verifySource($record[$field]);
            }
            $source->verifySource($record['factory']['source']);
            $source->classEntry($record['target']);
            $source->classEntry($record['factory']['class']);
            $pair = $record['target'].'::$'.$record['parameter'];
            if (isset($this->records[$pair])) {
                $source->deny('duplicate_contextual_pair');
            }
            $this->records[$pair] = $record;
        }
    }

    public function register(object $key, string $id, array $caller): array
    {
        if ($key !== $this->key) {
            throw new \LogicException('Contextual writer mismatch.');
        }
        $this->check();
        $matches = array_values(array_filter($this->records, static fn (array $record): bool => $record['id'] === $id));
        if (count($matches) !== 1 || $this->app->registrationScope->phase() !== 'register') {
            $this->source->deny();
        }
        $record = $matches[0];
        $provider = $this->app->selection->receipt['composition']['records'][$record['provider']]['target'] ?? null;
        if ($provider !== $this->app->registrationScope->current() || isset($this->ledger[$record['target']]['$'.$record['parameter']])
            || $this->app->getAlias($record['target']) !== $record['target']
            || $this->app->getAlias('$'.$record['parameter']) !== '$'.$record['parameter']) {
            $this->source->deny();
        }
        $site = $this->source->registration($id);
        $this->source->witness($record['registration_source'], $site['call_span'], $caller);
        $wrapper = function (RuntimeApplication $app) use ($id, $record): mixed {
            if ($app !== $this->app || ($this->ledger[$record['target']]['$'.$record['parameter']] ?? null) === null) {
                $this->source->deny('contextual_application_identity_mismatch');
            }
            $this->check();
            try {
                $app->composition->requireOperation($record);
            } catch (CapabilityUnavailable $exception) {
                $this->trace($record, 'rejection', $exception->reason);
                throw $exception;
            }
            foreach (['target_source', 'registration_source'] as $field) {
                $this->source->verifySource($record[$field]);
            }
            $this->source->verifySource($record['factory']['source']);
            $this->source->member($record['factory']['class'].'::'.$record['factory']['method']);
            $method = new \ReflectionMethod($record['factory']['class'], $record['factory']['method']);
            if (! $method->isPublic() || ! $method->isStatic() || count($method->getParameters()) !== 1
                || (string) $method->getParameters()[0]->getType() !== RuntimeApplication::class) {
                $this->source->deny('contextual_factory_signature_mismatch');
            }
            $this->trace($record, 'invocation', 'admitted');
            return ($record['factory']['class'])::{$record['factory']['method']}($app);
        };
        $this->ledger[$record['target']]['$'.$record['parameter']] = $wrapper;
        $this->trace($record, 'registration', 'admitted');
        return [$record['target'], '$'.$record['parameter'], $wrapper];
    }

    public function check(): void
    {
        if ($this->app->contextual !== $this->ledger || $this->app->contextualAttributes !== []) {
            $this->source->deny('contextual_table_identity_mismatch');
        }
        foreach ($this->records as $record) {
            if ($this->app->getAlias($record['target']) !== $record['target']
                || $this->app->getAlias('$'.$record['parameter']) !== '$'.$record['parameter']) {
                $this->source->deny('contextual_alias_identity_mismatch');
            }
        }
    }

    public function protects(string $abstract): bool
    {
        foreach ($this->records as $record) {
            if ($abstract === $record['target'] || $abstract === '$'.$record['parameter']) {
                return true;
            }
        }
        return false;
    }

    private function trace(array $record, string $phase, string $reason): void
    {
        $selection = $this->app->selection;
        $this->app->compositionTrace->record('di_context', ['record' => $record['id'], 'phase' => $phase,
            'runtime' => $selection->runtime(), 'process' => $selection->process(), 'revision' => $selection->receipt['revision'],
            'provider' => $record['provider'], 'registration_phase' => $this->app->registrationScope->phase(),
            'target' => $record['target'], 'parameter' => $record['parameter'], 'selector' => $record['selector'],
            'factory_class' => $record['factory']['class'], 'factory_method' => $record['factory']['method'],
            'registration_source' => $record['registration_source'], 'factory_source' => $record['factory']['source'],
            'target_source' => $record['target_source'], 'source_index_sha256' => $selection->composition()['di_admission']['audit']['sha256'],
            'capability' => $record['capability'], 'disposition' => $record['disposition'], 'reason' => $reason]);
    }
}
