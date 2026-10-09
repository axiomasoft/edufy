<?php
declare(strict_types=1);
$root = dirname(__DIR__, 5);
$attempts = [];
$map = require $root.'/vendor/composer/autoload_psr4.php';
$contractMap = array_column(json_decode(file_get_contents($root.'/architecture/manifests/contracts.json'), true)['contracts'], 'source', 'class');
$ownerModules = ['AiCore', 'Billing', 'ContentStudio', 'Marketplace', 'Messenger', 'Moderation', 'Social', 'Notifications', 'Platform'];
spl_autoload_register(static function (string $class) use ($root, $map, $ownerModules, $contractMap, &$attempts): void {
    if (str_starts_with($class, 'Chatom\\')) {
        $attempts[] = ['kind' => 'package_autoload', 'class' => $class];
        throw new RuntimeException('PACKAGE_BOUNDARY '.$class);
    }
    if (str_starts_with($class, 'App\\Runtime\\')) {
        if (!in_array($class, ['App\\Runtime\\RuntimeSelection', 'App\\Runtime\\CompositionManifest', 'App\\Runtime\\CapabilityUnavailable'], true)) throw new RuntimeException('Unadmitted runtime '.$class);
        require $root.'/app/Runtime/'.substr($class, 12).'.php';
        return;
    }
    if (str_starts_with($class, 'Platform\\')) {
        $path = $root.'/packages/kernel/src/'.str_replace('\\', '/', $class).'.php';
        if (is_file($path)) { require $path; return; }
    }
    if (isset($contractMap[$class])) { require $root.'/'.$contractMap[$class]['path']; return; }
    $module = explode('\\', $class)[0];
    if (in_array($module, $ownerModules, true)) {
        $path = $root.'/Modules/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($module) + 1)).'.php';
        if (is_file($path)) { require $path; return; }
    }
    if (is_dir($root.'/Modules/'.$module)) {
        $attempts[] = ['kind' => 'foreign_autoload', 'class' => $class];
        throw new RuntimeException('FOREIGN_BOUNDARY '.$class);
    }
    foreach ($map as $namespace => $directories) {
        if (!str_starts_with($class, $namespace)) continue;
        foreach ($directories as $directory) {
            if (!str_starts_with($directory, $root.'/vendor/')) continue;
            $path = $directory.'/'.str_replace('\\', '/', substr($class, strlen($namespace))).'.php';
            if (is_file($path)) { require $path; return; }
        }
    }
});
$container = new Illuminate\Container\Container;
function app(?string $abstract = null): mixed { global $container; return $abstract === null ? $container : $container->make($abstract); }
$selection = new App\Runtime\RuntimeSelection(['runtime' => 'community', 'process' => 'console', 'composition' => ['capabilities' => []]], $root);
$container->instance(App\Runtime\CompositionManifest::class, new App\Runtime\CompositionManifest($selection));
$rows = [];
$observe = static function (string $name, callable $operation) use (&$rows, &$attempts): void {
    $before = count($attempts);
    try { $result = $operation(); $rows[] = ['case' => $name, 'outcome' => 'returned', 'result' => $result, 'attempts' => array_slice($attempts, $before)]; }
    catch (Throwable $error) { $rows[] = ['case' => $name, 'outcome' => 'exception', 'class' => $error::class, 'message' => $error->getMessage(), 'operation' => $error instanceof App\Runtime\CapabilityUnavailable ? $error->operation : null, 'attempts' => array_slice($attempts, $before)]; }
};
$observe('pure.GateConnectionContext.default', static fn () => (new Messenger\Application\Gate\GateConnectionContext('actor', 'teacher', 'target', 'student'))->channelKind);
$observe('pure.GateConnectionContext.named_enum', static fn () => (new Messenger\Application\Gate\GateConnectionContext('actor', 'teacher', 'target', 'student', channelKind: Messenger\Contracts\ChannelKind::Direct))->channelKind->value);
$observe('pending.ChatomMessengerDriver.createChannel', static fn () => (new Messenger\Infrastructure\Chatom\ChatomMessengerDriver)->createChannel(Messenger\Contracts\ChannelKind::Direct, null, ['actor']));
$observe('pending.ChatomMessengerDriver.history', static fn () => (new Messenger\Infrastructure\Chatom\ChatomMessengerDriver)->history(new Messenger\Contracts\MessengerChannelRef('channel')));
$channelRef = new Messenger\Contracts\MessengerChannelRef('channel');
$messageRef = new Messenger\Contracts\MessengerMessageRef('message');
$driver = new Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
$observe('pending.ChatomMessengerDriver.direct', static fn () => $driver->direct('actor', 'target'));
$observe('pending.ChatomMessengerDriver.addMember', static fn () => $driver->addMember($channelRef, 'actor'));
$observe('pending.ChatomMessengerDriver.removeMember', static fn () => $driver->removeMember($channelRef, 'actor'));
$observe('pending.ChatomMessengerDriver.send', static fn () => $driver->send($channelRef, 'actor', 'body'));
$observe('pending.ChatomMessengerDriver.delete', static fn () => $driver->delete($channelRef, $messageRef, 'everyone'));
$observe('pending.ChatomMessengerDriver.hide', static fn () => $driver->hide($channelRef, $messageRef, 'actor'));
$observe('pending.ChatomMessengerDriver.reviewHistory', static fn () => $driver->reviewHistory($channelRef));
$registry = new ContentStudio\Infrastructure\Providers\ProviderRegistry;
(new ContentStudio\Infrastructure\Providers\ContentProviderBootstrap($registry))->registerDefaults();
$observe('descriptor.ContentProviderBootstrap.defaults', static fn () => array_map(static fn ($descriptor) => $descriptor->adapterName, $registry->allDescriptors()));
$request = new ContentStudio\Contracts\GenerationRequest('module', null, []);
$observe('pending.default_fake_video.generate', static fn () => $registry->video('fake_video_foreign')->generate($request)->externalRef);
$observe('pending.default_fake_tts.generate', static fn () => $registry->tts('fake_tts_ru')->generate($request)->externalRef);

// No connection is created: actual Eloquent's connection boundary is replaced by a throwing resolver.
$orm = 0;
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($orm) implements Illuminate\Database\ConnectionResolverInterface {
    public function __construct(private int &$attempts) {}
    public function connection($name = null) { ++$this->attempts; throw new RuntimeException('ORM_CONNECTION_BOUNDARY'); }
    public function getDefaultConnection() { return 'probe_unavailable'; }
    public function setDefaultConnection($name) { throw new RuntimeException('Connection configuration forbidden'); }
});
require $root.'/vendor/laravel/framework/src/Illuminate/Collections/functions.php';
require $root.'/vendor/laravel/framework/src/Illuminate/Collections/helpers.php';
require $root.'/vendor/laravel/framework/src/Illuminate/Support/helpers.php';
$observe('pending.HeldMessageStoreRepository.markReleased', static function () {
    $model = new Messenger\Domain\Models\HeldMessage;
    return (new Messenger\Infrastructure\Persistence\HeldMessageStoreRepository)->markReleased($model, 'released');
});
$observe('pending.AutoTopupGuard.disableAfterFailures', static function () {
    $model = new Billing\Domain\Models\CreditAccount;
    $model->forceFill(['auto_topup' => ['enabled' => true, 'failure_count' => 0, 'max_failures' => 3]]);
    (new Billing\Application\Topup\AutoTopupGuard)->disableAfterFailures($model);
});

$commands = json_decode(file_get_contents(__DIR__.'/../resume-owner-closures/command-entrypoints.json'), true);
foreach ($commands as $command) {
    $observe('guard.command.'.$command['class'], static fn () => $container->call([$container->build($command['class']), 'handle']));
}
$migrationCount = 0;
foreach (json_decode(file_get_contents(__DIR__.'/../resume-owner-closures/owned-source-frozen-input.json'), true) as $path => $hash) {
    if (!str_contains($path, '/database/migrations/')) continue;
    $migration = require $root.'/'.$path;
    foreach (['up', 'down'] as $method) {
        $observe('guard.migration.'.$path.'.'.$method, static fn () => $migration->$method());
        ++$migrationCount;
    }
}
$compatibility = [];
foreach (json_decode(file_get_contents(__DIR__.'/../resume-owner-closures/required-header-exports-proposal.json'), true)['exports'] as $header) {
    foreach ($header['consumer_paths'] as $path) {
        $class = str_replace(['/src/', '/', '.php'], ['/', '\\', ''], substr($path, 8));
        $observe('compatibility.'.$class, static function () use ($class, $header, &$compatibility) {
            if (!class_exists($class) || !is_subclass_of($class, $header['fqn'])) throw new RuntimeException('Interface compatibility failed');
            $compatibility[] = [$class, $header['fqn']];
            return true;
        });
    }
}
echo json_encode(['php' => PHP_VERSION, 'application_boot' => false, 'db_created' => false, 'orm_connection_attempts' => $orm, 'compatibility_classes' => count($compatibility), 'command_cases' => count($commands), 'migration_cases' => $migrationCount, 'cases' => $rows], JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
