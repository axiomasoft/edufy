<?php

declare(strict_types=1);

namespace Edufy\Kernel;

use App\Runtime\CompositionManifest;
use App\Runtime\RegistrationScope;
use App\Runtime\RuntimeSelection;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Attachments\LocalAttachmentRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Platform\Contracts\PersonalDataSubjectResolvers;
use Platform\Contracts\SettingsScopeRegistrar;
use Platform\Contracts\TenantContext;
use Platform\Contracts\TenantSqlOwnerExemptions;
use Platform\Infrastructure\Lifecycle\PersonalDataSubjectResolverRegistry;
use Platform\Infrastructure\StateMachine\StateMachineRegistry;
use Platform\Infrastructure\Tenancy\TenantContextResolver;
use Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry;
use Platform\Infrastructure\Tenancy\TenantSqlWriteOwnerRegistry;
use ReflectionClass;
use ReflectionFunction;

final class KernelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $allowsClass = function (string $class): bool {
            $selection = $this->app->make(RuntimeSelection::class);
            $namespace = strtok($class, '\\');

            if (! $selection->ownsModule($namespace) && ! ($namespace === 'Chatom' && $selection->runtime() === 'community')) {
                return false;
            }
            if (! class_exists($class)) {
                return false;
            }
            $file = (new ReflectionClass($class))->getFileName();
            $base = $selection->receipt['base_path'].'/';
            if (! is_string($file) || ! str_starts_with($file, $base)) {
                return false;
            }
            $relative = substr($file, strlen($base));

            return isset($selection->receipt['artifact']['files'][$relative]);
        };
        $admitRegistration = function (string $kind, string $target, array $callbacks): void {
            $manifest = $this->app->make(CompositionManifest::class);
            $provider = $this->app->make(RegistrationScope::class)->current();
            if ($provider === null) {
                throw new LogicException('Local registration must occur under an explicit owner provider.');
            }
            $record = $manifest->recordFor($kind, $target, $provider);
            if ($record === null || ! $manifest->enabled($record) || ! isset($record['callbacks'])
                || count($record['callbacks']) !== count($callbacks) || array_diff_key($record['callbacks'], $callbacks) !== []) {
                throw new LogicException('Unknown local registration or callback set: '.$kind.' '.$target);
            }
            $base = $manifest->selection->receipt['base_path'].'/';
            foreach ($callbacks as $name => $callback) {
                $expected = $record['callbacks'][$name];
                if ($callback === null && $expected === null) {
                    continue;
                }
                if (! $callback instanceof \Closure || ! is_array($expected)) {
                    throw new LogicException('Local callback declaration differs from composition.');
                }
                $reflection = new ReflectionFunction($callback);
                $file = $reflection->getFileName();
                if (! is_string($file) || ! str_starts_with($file, $base)
                    || substr($file, strlen($base)) !== $expected['path'] || $reflection->getStartLine() !== $expected['line']
                    || hash_file('sha256', $file) !== $expected['sha256']) {
                    throw new LogicException('Foreign or changed local registration callback.');
                }
            }
        };
        $this->app->singleton(StateMachineRegistry::class, fn (): StateMachineRegistry => new StateMachineRegistry($allowsClass));
        $this->app->alias(StateMachineRegistry::class, StateMachineRegistrar::class);
        $this->app->singleton(LocalLifecycleRegistry::class, fn (): LocalLifecycleRegistry => new LocalLifecycleRegistry($allowsClass));
        $this->app->alias(LocalLifecycleRegistry::class, LifecycleRegistrar::class);
        $this->app->singleton(LocalSettingsScopeRegistry::class, fn (): LocalSettingsScopeRegistry => new LocalSettingsScopeRegistry($admitRegistration));
        $this->app->alias(LocalSettingsScopeRegistry::class, SettingsScopeRegistrar::class);
        $this->app->singleton(LocalAttachmentRegistry::class, fn (): LocalAttachmentRegistry => new LocalAttachmentRegistry($admitRegistration));
        $this->app->alias(LocalAttachmentRegistry::class, AttachmentRegistrar::class);
        $this->app->singleton(LocalRetentionReaderRegistry::class, fn (): LocalRetentionReaderRegistry => new LocalRetentionReaderRegistry($allowsClass, $this->admitRetention(...)));
        $this->app->alias(LocalRetentionReaderRegistry::class, RetentionReaderRegistrar::class);
        $this->app->scoped(TenantContext::class, TenantContextResolver::class);
        $this->app->singleton(PersonalDataSubjectResolverRegistry::class, fn (): PersonalDataSubjectResolverRegistry => new PersonalDataSubjectResolverRegistry($allowsClass));
        $this->app->alias(PersonalDataSubjectResolverRegistry::class, PersonalDataSubjectResolvers::class);
        $this->app->singleton(TenantSqlOwnerExemptionRegistry::class, function () use ($allowsClass): TenantSqlOwnerExemptionRegistry {
            $publisher = null;
            $registry = new TenantSqlOwnerExemptionRegistry($allowsClass, $this->admitSql(...),
                static function ($registry, array $descriptor) use (&$publisher): void { $publisher($registry, $descriptor); });
            $app = $this->app;
            if (! $app instanceof \App\Runtime\RuntimeApplication) {
                throw new LogicException('SQL registry requires the exact runtime application.');
            }
            $publisher = $app->compositionTrace->sqlPublisher($registry, $app, $app->selection, $this->revalidateSql(...));

            return $registry;
        });
        $this->app->alias(TenantSqlOwnerExemptionRegistry::class, TenantSqlOwnerExemptions::class);
        $this->app->singleton(TenantSqlWriteOwnerRegistry::class, fn (): TenantSqlWriteOwnerRegistry => new TenantSqlWriteOwnerRegistry($allowsClass));
    }
    /** No executable class lookup occurs before this source witness boundary. */
    private function registryContext(?string $provider = null): array
    {
        $selection = $this->app->make(RuntimeSelection::class);
        $manifest = $this->app->make(CompositionManifest::class);
        if ($manifest->selection !== $selection || ($this->app instanceof \App\Runtime\RuntimeApplication && $this->app->selection !== $selection)) {
            throw new LogicException('registry-selection');
        }
        $provider ??= $this->app->make(RegistrationScope::class)->current();
        if ($provider === null || ! in_array($provider, $selection->composition()['providers'], true)) {
            throw new LogicException('registry-provider');
        }
        $owner = strtok($provider, '\\');
        if (! $selection->ownsModule($owner)) {
            throw new LogicException('registry-owner');
        }
        $record = $manifest->recordFor('provider', $provider);
        if ($record === null || ! $manifest->enabled($record) || ($record['provider'] ?? null) !== $provider) {
            throw new LogicException('registry-provider-record');
        }
        $source = $record['source'] ?? [];
        $path = $this->registryFile($selection, $source['path'] ?? '');
        if (($source['sha256'] ?? null) !== $path['sha256'] || ! str_starts_with($path['path'], 'Modules/'.$owner.'/')) {
            throw new LogicException('registry-provider-source');
        }

        return compact('selection', 'manifest', 'provider', 'owner', 'path');
    }

    private function registryFile(RuntimeSelection $selection, string $relative): array
    {
        $base = $selection->receipt['base_path'];
        if (! is_string($base) || realpath($base) !== $base || str_contains($base, '/./') || str_contains($base, '/../')) {
            throw new LogicException('registry-source-root');
        }
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')
            || preg_match('~(?:^|/)(?:\.|\.\.|)(?:/|$)~', $relative)) {
            throw new LogicException('registry-source-path');
        }
        $hash = $selection->receipt['artifact']['files'][$relative] ?? null;
        if (! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new LogicException('registry-source-inventory');
        }
        $absolute = $base;
        foreach (explode('/', $relative) as $segment) {
            $absolute .= '/'.$segment;
            if (is_link($absolute)) {
                throw new LogicException('registry-source-alias');
            }
        }
        if (realpath($absolute) !== $absolute || ! is_file($absolute)) {
            throw new LogicException('registry-source-path');
        }
        $bytes = file_get_contents($absolute);
        if ($bytes === false || hash('sha256', $bytes) !== $hash) {
            throw new LogicException('registry-source-hash');
        }

        return ['path' => $relative, 'absolute' => $absolute, 'sha256' => $hash, 'bytes' => $bytes];
    }

    private function registryMap(RuntimeSelection $selection, ?string $expectedHash = null): array
    {
        $source = $this->registryFile($selection, 'vendor/composer/autoload_classmap.php');
        if ($expectedHash !== null && $source['sha256'] !== $expectedHash) {
            throw new LogicException('registry-classmap-stale');
        }
        $map = (static function (string $path): mixed { return require $path; })($source['absolute']);
        if (! is_array($map)) {
            throw new LogicException('registry-classmap');
        }
        $base = $selection->receipt['base_path'].'/';
        foreach ($map as $class => $path) {
            if (! is_string($class) || $class === '' || ! is_string($path) || ! str_starts_with($path, $base)) {
                throw new LogicException('registry-classmap-entry');
            }
            $this->registryFile($selection, substr($path, strlen($base)));
        }

        return ['entries' => $map, 'sha256' => $source['sha256']];
    }

    private function registryClassSource(RuntimeSelection $selection, array $map, string $class): array
    {
        $path = $map['entries'][$class] ?? null;
        if (! is_string($path)) {
            throw new LogicException('registry-classmap-missing:'.$class);
        }
        $source = $this->registryFile($selection, substr($path, strlen($selection->receipt['base_path']) + 1));
        $relative = $source['path'];
        if (str_starts_with($relative, 'Modules/')) {
            $owner = explode('/', $relative)[1];
            if (! $selection->ownsModule($owner)) {
                $contracts = $this->registryFile($selection, 'runtime/contracts.json');
                $exports = json_decode($contracts['bytes'], true, flags: JSON_THROW_ON_ERROR)['contracts'] ?? [];
                if (! array_filter($exports, static fn (array $export): bool => ($export['source']['path'] ?? null) === $relative
                    && ($export['source']['sha256'] ?? null) === $source['sha256'] && in_array($selection->runtime(), $export['consumers'] ?? [], true))) {
                    throw new LogicException('registry-class-owner:'.$class);
                }
                $source['source_scope'] = 'contract';
            } else {
                $source['source_scope'] = 'owner';
            }
        } elseif (str_starts_with($relative, 'packages/kernel/src/')) {
            $source['source_scope'] = 'kernel';
        } elseif (str_starts_with($relative, 'app/Runtime/')) {
            $source['source_scope'] = 'runtime';
        } elseif (str_starts_with($relative, 'vendor/')) {
            $locked = $this->registryFile($selection, 'composer.lock');
            $packages = json_decode($locked['bytes'], true, flags: JSON_THROW_ON_ERROR)['packages'] ?? [];
            if (! array_filter($packages, static fn (array $package): bool => str_starts_with($relative, 'vendor/'.$package['name'].'/'))) {
                throw new LogicException('registry-unlocked-class:'.$class);
            }
            $source['source_scope'] = 'vendor';
        } else {
            throw new LogicException('registry-class-source:'.$class);
        }

        return $source;
    }

    private function registryGraph(RuntimeSelection $selection, array $map, \ReflectionClass $reflection, array &$visited): void
    {
        $class = $reflection->getName();
        if (isset($visited[$class])) {
            return;
        }
        $visited[$class] = true;
        if (! $reflection->isInternal()) {
            $source = $this->registryClassSource($selection, $map, $class);
            if ($reflection->getFileName() !== $source['absolute']) {
                throw new LogicException('registry-loaded-source:'.$class);
            }
        }
        $parent = $reflection->getParentClass();
        foreach (array_merge($parent ? [$parent] : [], $reflection->getInterfaces(), $reflection->getTraits()) as $dependency) {
            $this->registryGraph($selection, $map, $dependency, $visited);
        }
    }

    private function registryLoaded(RuntimeSelection $selection, array $map, string $class): void
    {
        $reflection = new ReflectionClass($class);
        if ($reflection->getName() !== $class) {
            throw new LogicException('registry-class-alias');
        }
        $visited = [];
        $this->registryGraph($selection, $map, $reflection, $visited);
    }

    /** Exclusive declaration loading; all previous callbacks return in exact order. */
    private function registryLoad(RuntimeSelection $selection, array $map, string $class): void
    {
        $this->registryClassSource($selection, $map, $class);
        $saved = spl_autoload_functions();
        $loader = function (string $requested) use ($selection, $map): void {
            $source = $this->registryClassSource($selection, $map, $requested);
            (static function (string $path): void { require_once $path; })($source['absolute']);
            $this->registryLoaded($selection, $map, $requested);
        };
        $failure = null;
        $restoreFailure = null;
        try {
            foreach ($saved as $callback) {
                if (! spl_autoload_unregister($callback)) {
                    throw new LogicException('registry-loader-unregister');
                }
            }
            if (! spl_autoload_register($loader)) {
                throw new LogicException('registry-loader-install');
            }
            if (! class_exists($class, false) && ! interface_exists($class, false) && ! trait_exists($class, false)) {
                $loader($class);
            }
            $this->registryLoaded($selection, $map, $class);
            if (spl_autoload_functions() !== [$loader]) {
                throw new LogicException('registry-loader-stack-changed');
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
        } finally {
            $restorationErrors = [];
            foreach (spl_autoload_functions() as $callback) {
                try {
                    if (! spl_autoload_unregister($callback)) {
                        $restorationErrors[] = 'registry-loader-cleanup';
                    }
                } catch (\Throwable $exception) {
                    $restorationErrors[] = $exception->getMessage();
                }
            }
            foreach ($saved as $callback) {
                try {
                    if (! spl_autoload_register($callback)) {
                        $restorationErrors[] = 'registry-loader-restore';
                    }
                } catch (\Throwable $exception) {
                    $restorationErrors[] = $exception->getMessage();
                }
            }
            if (spl_autoload_functions() !== $saved) {
                $restorationErrors[] = 'registry-loader-restoration';
            }
            if ($restorationErrors !== []) {
                $restoreFailure = new LogicException(implode('; ', $restorationErrors));
            }
        }
        if ($restoreFailure !== null) {
            throw new LogicException('registry-loader-restoration:'.$restoreFailure->getMessage().($failure ? '; body:'.$failure->getMessage() : ''), 0, $failure ?? $restoreFailure);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function registryCaptures(mixed $value, RuntimeSelection $selection, array $map, int $depth, array &$seen): void
    {
        if ($depth > 32) {
            throw new LogicException('registry-capture-depth');
        }
        if (is_scalar($value) || $value === null) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $entry) {
                $this->registryCaptures($entry, $selection, $map, $depth + 1, $seen);
            }
            return;
        }
        if (! is_object($value)) {
            throw new LogicException('registry-capture-resource');
        }
        $identity = spl_object_id($value);
        if (isset($seen[$identity])) {
            throw new LogicException('registry-capture-cycle');
        }
        $seen[$identity] = true;
        try {
            if ($value instanceof \Closure) {
                $this->registryClosure($value, $selection, $map, $depth + 1, $seen);
            } elseif ($value === $this->app) {
                $this->registryLoaded($selection, $map, $value::class);
            } else {
                $source = $this->registryClassSource($selection, $map, $value::class);
                if (! in_array($source['source_scope'], ['owner', 'kernel'], true)) {
                    throw new LogicException('registry-capture-owner');
                }
                $this->registryLoaded($selection, $map, $value::class);
            }
        } finally {
            unset($seen[$identity]);
        }
    }

    private function registryClosure(\Closure $closure, RuntimeSelection $selection, array $map, int $depth, array &$seen): void
    {
        $reflection = new ReflectionFunction($closure);
        $file = $reflection->getFileName();
        $base = $selection->receipt['base_path'].'/';
        if (! is_string($file) || ! str_starts_with($file, $base)) {
            throw new LogicException('registry-closure-source');
        }
        $source = $this->registryFile($selection, substr($file, strlen($base)));
        if (! str_starts_with($source['path'], 'packages/kernel/src/')
            && ! array_filter($selection->receipt['composition']['profiles'][$selection->runtime()]['modules'],
                static fn (string $owner): bool => str_starts_with($source['path'], 'Modules/'.$owner.'/'))) {
            throw new LogicException('registry-closure-owner');
        }
        $scope = $reflection->getClosureScopeClass();
        $bound = $reflection->getClosureThis();
        if ($scope !== null) {
            $scopeSource = $this->registryClassSource($selection, $map, $scope->getName());
            $applicationScope = $bound === $this->app && $scope->isInstance($this->app)
                && in_array($scopeSource['source_scope'], ['runtime', 'vendor'], true);
            if (($bound === $this->app && ! $applicationScope)
                || (! $applicationScope && ! in_array($scopeSource['source_scope'], ['owner', 'kernel'], true))) {
                throw new LogicException('registry-closure-scope');
            }
            $this->registryLoaded($selection, $map, $scope->getName());
        }
        if ($bound !== null) {
            $this->registryCaptures($bound, $selection, $map, $depth + 1, $seen);
        }
        foreach ($reflection->getStaticVariables() as $capture) {
            $this->registryCaptures($capture, $selection, $map, $depth + 1, $seen);
        }
    }

    private function admitRetention(string $id, string $readerClass, \Closure $factory, ?array $admitted = null): array
    {
        $context = $this->registryContext($admitted['provider'] ?? null);
        extract($context);
        $record = $manifest->recordFor('lifecycle', $id, $provider);
        if ($record === null || ! $manifest->enabled($record) || ($record['provider'] ?? null) !== $provider
            || ($record['source']['path'] ?? null) !== $path['path'] || ($record['source']['sha256'] ?? null) !== $path['sha256']) {
            throw new LogicException('registry-retention-record');
        }
        $this->witnessLex($path['bytes']);
        $witness = $this->witnessExact($provider, $id, $readerClass);
        $this->witnessBind($witness, $factory, $path['absolute'], $path['sha256']);
        if ($admitted !== null && ($admitted['process'] !== $selection->process() || $admitted['record'] !== $record
            || $admitted['witness'] !== $witness || $admitted['factory']['sha256'] !== $path['sha256'])) {
            throw new LogicException('registry-retention-stale');
        }
        $map = $this->registryMap($selection, $admitted['map_sha256'] ?? null);
        $providerSource = $this->registryClassSource($selection, $map, $provider);
        $readerSource = $this->registryClassSource($selection, $map, $readerClass);
        if ($providerSource['path'] !== $path['path'] || ! str_starts_with($readerSource['path'], 'Modules/'.$owner.'/')) {
            throw new LogicException('registry-witness-map');
        }
        $seen = [];
        $this->registryClosure($factory, $selection, $map, 0, $seen);
        $reflection = new ReflectionFunction($factory);
        $descriptor = ['provider' => $provider, 'process' => $selection->process(), 'record' => $record,
            'map_sha256' => $map['sha256'], 'reader_source' => ['path' => $readerSource['path'], 'sha256' => $readerSource['sha256']],
            'witness' => $witness,
            'factory' => ['path' => $path['path'], 'line' => $reflection->getStartLine(), 'sha256' => $path['sha256'],
                'source_scope' => 'owner', 'scope_class' => $reflection->getClosureScopeClass()?->getName(),
                'bound_class' => $reflection->getClosureThis() === null ? null : $reflection->getClosureThis()::class,
                'provider' => $provider, 'record' => $record['id']]];
        if ($admitted !== null && $descriptor !== $admitted) {
            throw new LogicException('registry-retention-stale');
        }
        $this->registryLoad($selection, $map, $provider);
        $this->registryLoad($selection, $map, $readerClass);

        return $descriptor;
    }

    private function admitSql(string $class, ?array $admitted = null): array
    {
        $context = $this->registryContext($admitted['provider'] ?? null);
        extract($context);
        $records = array_values(array_filter($manifest->records('lifecycle', false), static fn (array $record): bool => ($record['target'] ?? null) === $class));
        if (count($records) > 1) {
            throw new LogicException('registry-sql-record-ambiguous');
        }
        $record = $records[0] ?? null;
        if ($record !== null && (! $manifest->enabled($record) || ($record['provider'] ?? null) !== $provider
            || ($record['source']['path'] ?? null) !== $path['path'] || ($record['source']['sha256'] ?? null) !== $path['sha256'])) {
            throw new LogicException('registry-sql-record');
        }
        $this->witnessLex($path['bytes']);
        $witnesses = array_values(array_filter($this->witnessExtract($provider), static fn (array $witness): bool => $witness['registrar'] === 'Platform\\Contracts\\TenantSqlOwnerExemptions' && $witness['exemption'] === $class));
        if (count($witnesses) !== 1) {
            throw new LogicException('registry-sql-witness');
        }
        if ($admitted !== null && ($admitted['process'] !== $selection->process() || $admitted['record_value'] !== $record
            || $admitted['witness'] !== $witnesses[0] || $admitted['registration_source']['sha256'] !== $path['sha256'])) {
            throw new LogicException('registry-sql-stale');
        }
        $map = $this->registryMap($selection, $admitted['map_sha256'] ?? null);
        $providerSource = $this->registryClassSource($selection, $map, $provider);
        $source = $this->registryClassSource($selection, $map, $class);
        if ($providerSource['path'] !== $path['path'] || ! str_starts_with($source['path'], 'Modules/'.$owner.'/')) {
            throw new LogicException('registry-sql-map');
        }
        if ($admitted !== null && ($admitted['path'] !== $source['path'] || $admitted['sha256'] !== $source['sha256']
            || $admitted['owner'] !== $owner || $admitted['source_scope'] !== 'owner')) {
            throw new LogicException('registry-sql-stale');
        }
        $this->registryLoad($selection, $map, $provider);
        $this->registryLoad($selection, $map, $class);
        $descriptor = ['class' => $class, 'owner' => $owner, 'provider' => $provider, 'process' => $selection->process(),
            'path' => $source['path'], 'sha256' => $source['sha256'], 'source_scope' => 'owner',
            'registration_source' => ['path' => $path['path'], 'sha256' => $path['sha256']],
            'record' => $record['id'] ?? null, 'disposition' => $record['disposition'] ?? null, 'capability' => $record['capability'] ?? null,
            'map_sha256' => $map['sha256'], 'record_value' => $record, 'witness' => $witnesses[0]];
        if ($admitted !== null && $admitted !== $descriptor) {
            throw new LogicException('registry-sql-stale');
        }

        return $descriptor;
    }

    private function revalidateSql(array $descriptor): void
    {
        if (! isset($descriptor['class'], $descriptor['provider'])) {
            throw new LogicException('registry-sql-descriptor');
        }
        $this->admitSql($descriptor['class'], $descriptor);
    }

    // Private adaptation of the independently reviewed bounded witness grammar.
    private array $t = [];
    private array $pairs = [];
    private array $imports = [];
    private string $namespace = '';
    private function witnessLex(string $bytes)
    {
        $this->t = []; $this->pairs = []; $this->imports = []; $this->namespace = "";
        $offset = 0; $line = 1; $stringEnd = null;
        foreach (token_get_all($bytes, TOKEN_PARSE) as $raw) {
            $id = is_array($raw) ? $raw[0] : null;
            $s = is_array($raw) ? $raw[1] : $raw;
            $token = ['id'=>$id, 's'=>$s, 'from'=>$offset, 'to'=>$offset+strlen($s), 'line'=>$line, 'endLine'=>$line+substr_count($s,"\n")];
            $offset = $token['to']; $line = $token['endLine'];
            // Interpolated strings/heredocs are opaque, including their ${...} braces.
            if ($stringEnd !== null) {
                $k = array_key_last($this->t); $this->t[$k]['to'] = $offset; $this->t[$k]['endLine'] = $line;
                if (($stringEnd === T_END_HEREDOC && $id === T_END_HEREDOC) || ($id === null && $s === $stringEnd)) $stringEnd = null;
                continue;
            }
            if (in_array($id, [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
                throw new LogicException('unsupported-alternative-syntax');
            }
            if ($id === T_START_HEREDOC || ($id === null && ($s === '"' || $s === '`'))) {
                $stringEnd = $id === T_START_HEREDOC ? T_END_HEREDOC : $s;
                $token['id'] = T_CONSTANT_ENCAPSED_STRING; $token['s'] = '<opaque>'; $this->t[] = $token; continue;
            }
            if (!in_array($id, [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) $this->t[] = $token;
        }
        if ($stringEnd !== null) throw new LogicException('lexical-string');
        $stack = [];
        foreach ($this->t as $i=>$token) {
            if ($token['id'] !== null) continue;
            if (in_array($token['s'], ['(','[','{'],true)) $stack[] = $i;
            if (in_array($token['s'], [')',']','}'],true)) {
                $j = array_pop($stack);
                if ($j === null || ['('=>')','['=>']','{'=>'}'][$this->t[$j]['s']] !== $token['s']) throw new LogicException('delimiter');
                $this->pairs[$j]=$i; $this->pairs[$i]=$j;
            }
        }
        if ($stack) throw new LogicException('delimiter');
    }
    private function witnessS(int $i): string { return $this->t[$i]['s'] ?? ''; }
    private function witnessId(int $i): ?int { return $this->t[$i]['id'] ?? null; }
    private function witnessExpect(int &$i, string $s): void { if ($this->witnessS($i) !== $s) throw new LogicException('expected:'.$s); ++$i; }
    private function witnessName(int &$i): string
    {
        if (!in_array($this->witnessId($i), [T_STRING,T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED,T_NAME_RELATIVE],true)) throw new LogicException('class-name');
        return $this->witnessS($i++);
    }
    private function witnessResolve(string $name): string
    {
        if (str_starts_with($name,'\\')) return substr($name,1);
        if (str_starts_with(strtolower($name),'namespace\\')) return $this->namespace.'\\'.substr($name,10);
        $parts=explode('\\',$name); $key=strtolower($parts[0]);
        if (isset($this->imports[$key])) { array_shift($parts); return $this->imports[$key].($parts ? '\\'.implode('\\',$parts):''); }
        return ($this->namespace ? $this->namespace.'\\':'').$name;
    }
    private function witnessClassRef(int &$i): string { $n=$this->witnessResolve($this->witnessName($i)); $this->witnessExpect($i,'::'); $this->witnessExpect($i,'class'); return $n; }
    private function witnessSpan(int $a,int $b): array { return ['from'=>$this->t[$a]['from'],'to'=>$this->t[$b]['to'],'line'=>$this->t[$a]['line'],'endLine'=>$this->t[$b]['endLine']]; }
    private function witnessFunctionEnd(int $i): int
    {
        $arrow=$this->witnessId($i) === T_FN;
        ++$i; if ($this->witnessS($i)==='&') ++$i;
        $this->witnessExpect($i,'('); $i=$this->pairs[$i-1]+1;
        if ($this->witnessId($i)===T_USE) { ++$i; $this->witnessExpect($i,'('); $i=$this->pairs[$i-1]+1; }
        if ($this->witnessS($i)===':') { ++$i; if ($this->witnessS($i)==='?') ++$i; $this->witnessName($i); }
        if (!$arrow) { $this->witnessExpect($i,'{'); return $this->pairs[$i-1]; }
        $this->witnessExpect($i,'=>'); $start=$i;
        for (; $i<count($this->t); ++$i) {
            if ($this->witnessId($i)===null && in_array($this->witnessS($i),['(','[','{'],true)) { $i=$this->pairs[$i]; continue; }
            if (in_array($this->witnessS($i),[',',';',')',']','}'],true)) return $i-1;
        }
        throw new LogicException('arrow-end');
    }
    private function witnessAnonymousSpans(): array
    {
        $out=[];
        foreach ($this->t as $i=>$token) {
            if ($token['id']!==T_FN && !($token['id']===T_FUNCTION && in_array($this->witnessS($i+1),['(','&'],true))) continue;
            $start=$this->witnessId($i-1)===T_STATIC ? $i-1 : $i;
            $out[]=$this->witnessSpan($start,$this->witnessFunctionEnd($i));
        }
        return $out;
    }
    private function witnessFactory(int &$i,string $reader): array
    {
        $start=$i;
        if ($this->witnessId($i)===T_FN) {
            ++$i; $this->witnessExpect($i,'('); $this->witnessExpect($i,')'); $this->witnessExpect($i,'=>');
            $this->witnessReceiver($i); if ($this->witnessClassRef($i)!==$reader) throw new LogicException('factory-reader'); $this->witnessExpect($i,')');
        } else {
            if ($this->witnessId($i)===T_STATIC) ++$i;
            if ($this->witnessId($i)!==T_FUNCTION) throw new LogicException('factory-form'); ++$i;
            $this->witnessExpect($i,'('); $this->witnessExpect($i,')');
            if ($this->witnessId($i)===T_USE) {
                ++$i; $this->witnessExpect($i,'('); $seen=[];
                do {
                    if ($this->witnessS($i)==='&') ++$i;
                    if ($this->witnessId($i)!==T_VARIABLE || isset($seen[$this->witnessS($i)])) throw new LogicException('capture');
                    $seen[$this->witnessS($i++)]=true;
                    if ($this->witnessS($i)!==',') break; ++$i; if ($this->witnessS($i)===')') break;
                } while(true);
                $this->witnessExpect($i,')');
            }
            if ($this->witnessS($i)===':') { ++$i; $this->witnessName($i); }
            $this->witnessExpect($i,'{'); $i=$this->pairs[$i-1]+1;
        }
        if (!in_array($this->witnessS($i),[',',')'],true)) throw new LogicException('factory-suffix');
        $span=$this->witnessSpan($start,$i-1);
        foreach ($this->witnessAnonymousSpans() as $other) {
            if ($span['from']!==$other['from'] && $span['line']===$other['line'] && $span['endLine']===$other['endLine']) throw new LogicException('factory-line-ambiguity');
        }
        return $span;
    }
    private function witnessReceiver(int &$i): void
    {
        foreach (['$this','->','app','->','make','('] as $s) $this->witnessExpect($i,$s);
    }
    private function witnessStatement(int $start,string $provider): ?array
    {
        $i=$start;
        try { $this->witnessReceiver($i); $registrar=$this->witnessClassRef($i); $this->witnessExpect($i,')'); $this->witnessExpect($i,'->'); $this->witnessExpect($i,'register'); $this->witnessExpect($i,'('); }
        catch (LogicException) { return null; }
        if (!in_array($registrar,['Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar','Platform\\Contracts\\TenantSqlOwnerExemptions'],true)) return null;
        $args=[]; $factoryStart=null; $factorySpan=null;
        while ($this->witnessS($i)!==')') {
            if ($this->witnessId($i)!==T_STRING) throw new LogicException('named-argument');
            $key=$this->witnessS($i++); $this->witnessExpect($i,':');
            if (array_key_exists($key,$args)) throw new LogicException('duplicate-argument');
            if ($registrar==='Platform\\Contracts\\TenantSqlOwnerExemptions') {
                if ($key!=='exemption') throw new LogicException('unknown-argument');
                $this->witnessExpect($i,'new'); $args[$key]=$this->witnessResolve($this->witnessName($i));
                if ($this->witnessS($i)==='(') { ++$i; $this->witnessExpect($i,')'); }
            } elseif ($key==='id') {
                if ($this->witnessId($i)!==T_CONSTANT_ENCAPSED_STRING) throw new LogicException('literal-id');
                $s=$this->witnessS($i++); $quote=$s[0] ?? '';
                if (!in_array($quote,["'",'"'],true) || substr($s,-1)!==$quote) throw new LogicException('literal-id');
                $value=substr($s,1,-1);
                if ($value==='' || strspn($value,'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-')!==strlen($value)) throw new LogicException('literal-id');
                $args[$key]=$value;
            } elseif ($key==='readerClass') $args[$key]=$this->witnessClassRef($i);
            elseif ($key==='factory') {
                $factoryStart=$i; $end=$this->witnessFunctionEnd($this->witnessId($i)===T_STATIC ? $i+1:$i);
                $args[$key]=true; $i=$end+1;
            } else throw new LogicException('unknown-argument');
            if ($this->witnessS($i)===')') break;
            $this->witnessExpect($i,',');
        }
        $this->witnessExpect($i,')'); $this->witnessExpect($i,';');
        if ($registrar==='Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar') {
            if (count($args)!==3 || !isset($args['id'],$args['readerClass'],$args['factory'])) throw new LogicException('argument-set');
            $j=$factoryStart; $factorySpan=$this->witnessFactory($j,$args['readerClass']);
            if ($j!==$this->witnessFunctionEnd($this->witnessId($factoryStart)===T_STATIC ? $factoryStart+1:$factoryStart)+1) throw new LogicException('factory-consumption');
        } elseif (count($args)!==1) throw new LogicException('argument-set');
        return ['provider'=>$provider,'registrar'=>$registrar,'id'=>$args['id']??null,'readerClass'=>$args['readerClass']??null,'exemption'=>$args['exemption']??null,'call'=>$this->witnessSpan($start,$i-1),'factory'=>$factorySpan];
    }
    private function witnessExtract(string $provider): array
    {
        $classes=[]; $namespaces=0; $classSeen=false;
        for ($i=0;$i<count($this->t);++$i) {
            if ($this->witnessId($i)===T_NAMESPACE) { if (++$namespaces>1) throw new LogicException('namespace-count'); ++$i; $this->namespace=$this->witnessName($i); $this->witnessExpect($i,';'); --$i; }
            elseif ($this->witnessId($i)===T_USE) {
                if ($classSeen) throw new LogicException('late-import');
                ++$i;
                do {
                    if ($this->witnessId($i)===T_NAME_RELATIVE) throw new LogicException('import-relative');
                    $name=$this->witnessName($i); $alias=substr(strrchr('\\'.$name,'\\'),1);
                    if ($this->witnessId($i)===T_AS) { ++$i; if ($this->witnessId($i)!==T_STRING) throw new LogicException('import-alias'); $alias=$this->witnessS($i++); }
                    if (isset($this->imports[strtolower($alias)])) throw new LogicException('import-duplicate');
                    $this->imports[strtolower($alias)]=ltrim($name,'\\');
                    if ($this->witnessS($i)!==',') break; ++$i;
                } while(true);
                $this->witnessExpect($i,';'); --$i;
            } elseif ($this->witnessId($i)===T_CLASS && $this->witnessS($i-1)!=='::' && $this->witnessId($i-1)!==T_NEW) {
                $classSeen=true; $j=$i+1; $name=$this->witnessName($j); while($this->witnessS($j)!=='{' && $j<count($this->t)) ++$j;
                if (($this->namespace ? $this->namespace.'\\':'').$name===$provider) $classes[]=[$j,$this->pairs[$j]];
                $i=$this->pairs[$j];
            } elseif (isset($this->pairs[$i]) && in_array($this->witnessS($i),['(','[','{'],true)) $i=$this->pairs[$i];
        }
        if ($namespaces!==1) throw new LogicException('namespace-count');
        if (count($classes)!==1) throw new LogicException('provider-class');
        [$a,$b]=$classes[0]; $boots=[];
        for ($i=$a+1;$i<$b;++$i) {
            if ($this->witnessId($i)===T_FUNCTION && $this->witnessS($i+1)==='boot') {
                $j=$i+2; $this->witnessExpect($j,'('); $j=$this->pairs[$j-1]+1;
                while (!in_array($this->witnessS($j),['{',';'],true)) ++$j;
                if ($this->witnessS($j)==='{') $boots[]=[$j,$this->pairs[$j]];
            }
            if (isset($this->pairs[$i]) && in_array($this->witnessS($i),['(','[','{'],true)) $i=$this->pairs[$i];
        }
        if (count($boots)!==1) throw new LogicException('provider-boot');
        [$a,$b]=$boots[0]; $out=[]; $statementStart=true;
        for ($i=$a+1;$i<$b;++$i) {
            if ($statementStart && $this->witnessS($i)==='$this') { $w=$this->witnessStatement($i,$provider); if ($w!==null) $out[]=$w; }
            if ($this->witnessS($i)===';') { $statementStart=true; continue; }
            if (isset($this->pairs[$i]) && in_array($this->witnessS($i),['(','[','{'],true)) { $brace=$this->witnessS($i)==='{'; $i=$this->pairs[$i]; if ($brace) $statementStart=true; continue; }
            $statementStart=false;
        }
        return $out;
    }
    private function witnessExact(string $provider,string $id,string $reader): array
    {
        $matches=array_values(array_filter($this->witnessExtract($provider),fn($w)=>$w['registrar']==='Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar' && $w['id']===$id));
        if (count($matches)!==1) throw new LogicException('witness-count');
        if ($matches[0]['readerClass']!==$reader) throw new LogicException('reader-mismatch');
        return $matches[0];
    }
    private static function witnessBind(array $w,\Closure $factory,string $path,string $sha): void
    {
        $r=new ReflectionFunction($factory);
        if (realpath($r->getFileName() ?: '')!==realpath($path) || $sha!==hash_file('sha256',$path)) throw new LogicException('reflection-source');
        if ($r->getStartLine()!==$w['factory']['line'] || $r->getEndLine()!==$w['factory']['endLine']) throw new LogicException('reflection-span');
    }
}
