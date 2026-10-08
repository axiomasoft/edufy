<?php

declare(strict_types=1);

namespace {
    // Pure in-memory test. No Application, .env, DB, network or storage setup.
    $root = dirname(__DIR__, 2);
    $manifest = json_decode(file_get_contents($root.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
    $classMap = [];
    foreach ($manifest['files'] as $entry) {
        $classMap[$entry['class']] = $root.'/'.$entry['source']['path'];
    }
    require $root.'/vendor/autoload.php';
    // Composer registers itself with prepend; put the new exact map first.
    spl_autoload_register(static function (string $class) use ($classMap): void {
        if (isset($classMap[$class])) {
            require_once $classMap[$class];
        }
    }, true, true);
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
}

namespace HybridKernelTest {
    class Model extends \Illuminate\Database\Eloquent\Model
    {
        use \Platform\Infrastructure\StateMachine\HasStateMachine;

        public function __construct(array $attributes = [])
        {
            throw new \LogicException('Model construction is forbidden during registration/snapshot.');
        }
    }

    class Policy implements \Platform\Contracts\RetentionPolicy
    {
        public function model(): string { return Model::class; }
        public function mechanism(): string { return 'test'; }
        public function settingKey(): string { return 'test'; }
        public function guards(): array { return []; }
        public function purge(\Carbon\CarbonImmutable $at): \Platform\Contracts\RetentionResult { throw new \LogicException('Policy execution is forbidden in metadata probes.'); }
    }

    class Handler implements \Platform\Contracts\ErasureHandler
    {
        public function erase(string $subjectUserId, ?float $deadline = null): ?\Platform\Contracts\ErasureReport { throw new \LogicException('Handler execution is forbidden in metadata probes.'); }
    }

    class WrongType {}

    class RetainedModel extends Model {}

    class Reader implements \Platform\Contracts\RetentionHoldReader
    {
        public function skipReason(string $table, string $rowId): ?string
        {
            throw new \LogicException('Hold lookup must not run in registration/snapshot.');
        }
    }

    class PersonalResolver implements \Platform\Contracts\PersonalDataSubjectResolver
    {
        public function key(): string { return 'test-subject'; }
    }

    class Exemption implements \Platform\Contracts\TenantSqlOwnerExemption
    {
        public function bypassesStatement(string $sql): bool { throw new \LogicException('Unexpected exemption effect.'); }
        public function bypassesPlatformRead(string $sql, array $frames): bool { throw new \LogicException('Unexpected exemption effect.'); }
        public function bypassesSelect(string $table, array $frames): bool { throw new \LogicException('Unexpected exemption effect.'); }
        public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, \Illuminate\Database\Connection $connection): bool { throw new \LogicException('Unexpected exemption effect.'); }
    }
}

namespace {
    use Edufy\Kernel\Attachments\LocalAttachmentRegistry;
    use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
    use Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry;
    use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
    use HybridKernelTest\Exemption;
    use HybridKernelTest\Handler;
    use HybridKernelTest\Model;
    use HybridKernelTest\PersonalResolver;
    use HybridKernelTest\Policy;
    use HybridKernelTest\Reader;
    use HybridKernelTest\RetainedModel;
    use HybridKernelTest\WrongType;
    use Platform\Contracts\NamedStateCarrier;
    use Platform\Contracts\NamedTransition;
    use Platform\Infrastructure\Lifecycle\PersonalDataSubjectResolverRegistry;
    use Platform\Infrastructure\StateMachine\StateMachineRegistry;
    use Platform\Infrastructure\Tenancy\TenantContextResolver;
    use Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry;
    use Platform\Infrastructure\Tenancy\TenantSqlWriteOwnerRegistry;

    $checks = 0;
    $check = static function (bool $condition, string $name) use (&$checks): void {
        $checks++;
        if (! $condition) {
            throw new RuntimeException('FAIL: '.$name);
        }
    };
    $denied = static function (Closure $operation, string $name) use ($check): void {
        try {
            $operation();
        } catch (LogicException) {
            $check(true, $name);

            return;
        }
        $check(false, $name);
    };
    $allows = static fn (string $class): bool => str_starts_with($class, 'HybridKernelTest\\') && class_exists($class);
    $called = 0;
    $effect = static function () use (&$called): bool { $called++; return true; };
    $admit = static function (string $kind, string $target, array $callbacks): void {
        if (! in_array($kind.':'.$target, ['settings:scope:owner', 'settings:parents:owner', 'attachment:local'], true)) {
            throw new LogicException('Unlisted composition registration.');
        }
        foreach ($callbacks as $callback) {
            if ($callback !== null && (new ReflectionFunction($callback))->getFileName() !== __FILE__) {
                throw new LogicException('Foreign callback source.');
            }
        }
    };

    $life = new LocalLifecycleRegistry($allows);
    $life->register(Model::class, Policy::class);
    $life->registerErasure('test', Handler::class, [Model::class], 'owner-declared-basis');
    $snapshot = $life->snapshot();
    $check($snapshot['erasures']['test']['retention_basis'] === 'owner-declared-basis', 'retention basis preserved');
    $check($life->erasureContour(Model::class) === 'test', 'model maps to declared contour');
    $denied(fn () => $life->register(Model::class, Policy::class), 'duplicate lifecycle declaration');
    $denied(fn () => $life->register(stdClass::class, Policy::class), 'foreign lifecycle model');
    $denied(fn () => $life->register(WrongType::class, Policy::class), 'local wrong-type lifecycle model');
    $denied(fn () => $life->register(RetainedModel::class, WrongType::class), 'local wrong-type retention policy');
    $denied(fn () => $life->register('HybridKernelTest\\Missing', Policy::class), 'missing lifecycle class');
    $denied(fn () => $life->registerErasure('bad-handler', WrongType::class, [RetainedModel::class]), 'local wrong-type erasure handler');
    $denied(fn () => $life->registerErasure('other', Handler::class, [Policy::class, Model::class]), 'conflicting erasure set');
    $check($life->snapshot() === $snapshot, 'invalid complete erasure set is atomic');

    $settings = new LocalSettingsScopeRegistry($admit);
    $settings->registerScope('owner', $effect);
    $settings->registerParents('owner', $effect);
    $check($settings->snapshot()['checks']['owner']['execution_resolved'] === false && $called === 0, 'settings snapshot is lazy');
    $denied(fn () => $settings->registerScope('owner', $effect), 'duplicate scope');
    $denied(fn () => $settings->registerParents('owner', $effect), 'duplicate ancestry');
    $denied(fn () => $settings->registerScope('unknown', $effect), 'unlisted scope');
    $denied(fn () => (new LocalSettingsScopeRegistry)->registerScope('owner', $effect), 'unscoped settings registry');

    $attachments = new LocalAttachmentRegistry($admit);
    $attachments->register('local', $effect, $effect, $effect);
    $check($attachments->snapshot()['local']['visibility']['execution_resolved'] === false && $called === 0, 'attachment snapshot is lazy');
    $denied(fn () => $attachments->register('local', $effect), 'duplicate attachment declaration');
    $denied(fn () => $attachments->register('Identity\\Domain\\Models\\User', $effect), 'foreign unlisted attachment type');
    $denied(fn () => (new LocalAttachmentRegistry)->register('local', $effect), 'unscoped attachment registry');

    $readerCalls = 0;
    $readers = new LocalRetentionReaderRegistry($allows, static function (string $id, string $class, \Closure $factory, ?array $admitted = null): array {
        return $admitted ?? ['factory' => ['path' => __FILE__, 'line' => (new \ReflectionFunction($factory))->getStartLine()]];
    });
    $readers->register('owner', Reader::class, static function () use (&$readerCalls): Reader { $readerCalls++; return new Reader; });
    $check($readers->snapshot()['owner']['execution_resolved'] === false && $readerCalls === 0, 'reader factory is not run by snapshot');
    $denied(fn () => $readers->register('owner', Reader::class, fn () => new Reader), 'duplicate hold reader');
    $denied(fn () => $readers->register('foreign', stdClass::class, fn () => new stdClass), 'foreign hold reader');
    $denied(fn () => $readers->register('wrong-type', WrongType::class, fn () => new WrongType), 'local wrong-type hold reader');
    $check($readers->resolve('owner') instanceof Reader && $readerCalls === 1, 'explicit owner reader resolution');
    $readers->register('wrong-result', Reader::class, fn () => new stdClass);
    $denied(fn () => $readers->resolve('wrong-result'), 'factory return identity enforced');

    $fsm = new StateMachineRegistry($allows);
    $edge = new NamedTransition('local.approve', ['draft'], 'approved', $effect, $effect, $effect);
    $fsm->register('local', Model::class, [$edge]);
    $fsm->registerCreation('local', 'local.request', $effect);
    $fsmSnapshot = $fsm->snapshot();
    $check($fsmSnapshot['subjects']['local']['edges']['local.approve']['to'] === 'approved' && $called === 0, 'real FSM topology without model construction or callback effect');
    $check($fsmSnapshot['creations']['local']['local.request']['execution_resolved'] === false, 'creation factory stays lazy');
    $denied(fn () => $fsm->register('local', Model::class, [$edge]), 'duplicate FSM edge');
    $denied(fn () => $fsm->register('foreign', stdClass::class, [$edge]), 'foreign FSM class');
    $denied(fn () => $fsm->register('wrong', Model::class, [new stdClass]), 'edge descriptor type enforced');
    $check($fsm->snapshot() === $fsmSnapshot, 'invalid FSM declaration is atomic');
    $denied(fn () => (new StateMachineRegistry)->register('unscoped', Model::class, [$edge]), 'unscoped registry fails closed');
    $carrierRead = static function () use (&$called): string { $called++; return 'draft'; };
    $carrierChanges = static function () use (&$called): array { $called++; return []; };
    $carrierVerify = static function () use (&$called): bool { $called++; return true; };
    $carrierSuccessor = static function () use (&$called): string { $called++; return 'id'; };
    $fsm->register('with-carrier', RetainedModel::class, [$edge], new NamedStateCarrier(['status'], $carrierRead, $carrierChanges, $carrierVerify, $carrierSuccessor));
    $carrier = $fsm->snapshot()['subjects']['with-carrier']['carrier'];
    $check(count($carrier) === 4 && $carrier['read']['line'] !== $carrier['changes']['line'] && $called === 0, 'all carrier callback sources distinguished without execution');

    // Stateful Platform facade must consume the same generic declaration map.
    require_once $root.'/Modules/Platform/src/Infrastructure/Lifecycle/RegistryImpl.php';
    require_once $root.'/Modules/Platform/src/Infrastructure/Lifecycle/RetainPersonalDataPolicy.php';
    $sharedLife = new LocalLifecycleRegistry($allows);
    $sharedLife->registerErasure('retained', Handler::class, [RetainedModel::class], 'declared legal basis');
    $facade = new \Platform\Infrastructure\Lifecycle\RegistryImpl(new \Illuminate\Container\Container, $sharedLife);
    $check($facade->policyFor(RetainedModel::class) instanceof \Platform\Infrastructure\Lifecycle\RetainPersonalDataPolicy, 'new registrar retained basis consumed by Platform facade');
    $check(isset($facade->policies()[RetainedModel::class]), 'basis-only models included by facade enumeration');
    $sharedLife->register(Model::class, Policy::class);
    $check($facade->policyFor(Model::class) instanceof Policy, 'explicit owner retention policy preserved');
    foreach (['facade', 'registrar'] as $registrationApi) {
        foreach (['policy-first', 'erasure-first'] as $order) {
            $declarations = new LocalLifecycleRegistry($allows);
            $ownerFacade = new \Platform\Infrastructure\Lifecycle\RegistryImpl(new \Illuminate\Container\Container, $declarations);
            $registration = $registrationApi === 'facade' ? $ownerFacade : $declarations;
            if ($order === 'policy-first') {
                $registration->register(Model::class, Policy::class);
            }
            $registration->registerErasure('same-model', Handler::class, [Model::class], 'basis at registration');
            if ($order === 'erasure-first') {
                $registration->register(Model::class, Policy::class);
            }
            $resolved = $ownerFacade->policyFor(Model::class);
            $check($order === 'policy-first' ? $resolved instanceof Policy : $resolved instanceof \Platform\Infrastructure\Lifecycle\RetainPersonalDataPolicy,
                'same-model retention order preserved through '.$registrationApi.' '.$order);
        }
    }

    // Exercise the real provider's declaration/source/owner admission in a
    // pure Container. This declared receipt fixture is not an artifact boot.
    foreach (['RuntimeSelection', 'CompositionManifest', 'RegistrationScope'] as $name) {
        require_once $root.'/app/Runtime/'.$name.'.php';
    }
    $callbackSource = ['path' => 'scripts/hybrid/test-kernel.php', 'line' => (new ReflectionFunction($effect))->getStartLine(), 'sha256' => hash_file('sha256', __FILE__)];
    $records = [
        'fixture.settings' => ['id' => 'fixture.settings', 'kind' => 'settings', 'target' => 'scope:owner', 'provider' => 'HybridKernelTest\\Provider', 'processes' => ['console'], 'disposition' => 'active', 'callbacks' => ['authorize' => $callbackSource]],
        'fixture.attachment' => ['id' => 'fixture.attachment', 'kind' => 'attachment', 'target' => 'local', 'provider' => 'HybridKernelTest\\Provider', 'processes' => ['console'], 'disposition' => 'active', 'callbacks' => ['visibility' => $callbackSource, 'archive_policy' => null, 'named_file_references' => null]],
    ];
    $selection = new \App\Runtime\RuntimeSelection(['base_path' => $root, 'runtime' => 'school', 'process' => 'console',
        'artifact' => ['files' => ['scripts/hybrid/test-kernel.php' => hash_file('sha256', __FILE__)]],
        'composition' => ['profiles' => ['school' => ['modules' => ['HybridKernelTest'], 'processes' => ['console' => ['records' => array_keys($records)]]]], 'records' => $records]]);
    $container = new \Illuminate\Container\Container;
    $scope = new \App\Runtime\RegistrationScope;
    $container->instance(\App\Runtime\RuntimeSelection::class, $selection);
    $container->instance(\App\Runtime\CompositionManifest::class, new \App\Runtime\CompositionManifest($selection));
    $container->instance(\App\Runtime\RegistrationScope::class, $scope);
    (new \Edufy\Kernel\KernelServiceProvider($container))->register();
    $actualSettings = $container->make(LocalSettingsScopeRegistry::class);
    $actualAttachments = $container->make(LocalAttachmentRegistry::class);
    $denied(fn () => $actualSettings->registerScope('owner', $effect), 'real provider requires registration scope');
    $denied(fn () => $scope->run('HybridKernelTest\\OtherProvider', fn () => $actualSettings->registerScope('owner', $effect)), 'real provider rejects unapproved provider');
    $scope->run('HybridKernelTest\\Provider', function () use ($actualSettings, $actualAttachments, $effect): void {
        $actualSettings->registerScope('owner', $effect);
        $actualAttachments->register('local', $effect);
    });
    $check(isset($actualSettings->snapshot()['checks']['owner']) && isset($actualAttachments->snapshot()['local']), 'real provider admits exact callback source and records');
    $denied(fn () => $scope->run('HybridKernelTest\\Provider', fn () => $actualAttachments->register('foreign', $effect)), 'real provider rejects unknown declaration');
    $actualLife = $container->make(LocalLifecycleRegistry::class);
    $actualLife->register(Model::class, Policy::class);
    $check($actualLife->policyClass(Model::class) === Policy::class, 'real provider local class inventory admission');
    $denied(fn () => $actualLife->register('Identity\\Domain\\Models\\User', Policy::class), 'real provider rejects foreign ORM before resolving it');

    $personal = new PersonalDataSubjectResolverRegistry($allows);
    $personal->register(new PersonalResolver);
    $check($personal->snapshot() === ['test-subject' => PersonalResolver::class], 'personal descriptor snapshot');
    $denied(fn () => $personal->register(new PersonalResolver), 'duplicate resolver key');
    $exemptions = new TenantSqlOwnerExemptionRegistry($allows);
    $exemptions->register(new Exemption);
    $check($exemptions->snapshot() === [Exemption::class], 'SQL exemption snapshot never calls owner lookup');
    $denied(fn () => $exemptions->register(new Exemption), 'duplicate SQL exemption');
    $writers = new TenantSqlWriteOwnerRegistry($allows);
    $writers->register(Handler::class, 'write');
    $denied(fn () => $writers->register(Handler::class, 'write'), 'duplicate SQL write method');
    $denied(fn () => $writers->register(stdClass::class, 'write'), 'foreign SQL write owner');
    $check($writers->allowsFrame(Handler::class, 'write') && ! $writers->allowsFrame(Handler::class, 'other'), 'write admission is exact method');

    $tenant = new TenantContextResolver;
    $school = '00000000-0000-4000-8000-000000000001';
    $denied(fn () => $tenant->schoolId(), 'unscoped tenant denied');
    $tenant->runForSchool($school, function () use ($tenant, $school, $check): void {
        $check($tenant->schoolId() === $school && ! $tenant->isPlatform(), 'school scope installed');
        $tenant->runPlatform(function () use ($tenant, $check): void { $check($tenant->schoolId() === null && $tenant->isPlatform(), 'nested local scope installed'); });
        $check($tenant->schoolId() === $school && ! $tenant->isPlatform(), 'scope restored after nested call');
    });
    $denied(fn () => $tenant->schoolId(), 'scope restored after outer call');
    $check($called === 0, 'all metadata probes had zero callback effects');

    foreach ($manifest['files'] as $entry) {
        $check(is_file($root.'/'.$entry['source']['path']), 'canonical kernel file exists');
        if (isset($entry['original_source'])) {
            $check(! file_exists($root.'/'.$entry['original_source']['path']), 'old implementation removed');
        }
    }
    echo json_encode(['status' => 'PASS', 'assertions' => $checks, 'resources' => 'in_memory_only', 'php' => PHP_VERSION, 'runtime_matrix' => 'not_run'], JSON_THROW_ON_ERROR).PHP_EOL;
}
