<?php
/** Disposable framework probe. Run only inside a network-disabled container with tmpfs /tmp. */
declare(strict_types=1);

if (getenv('EDUFY_ARCH_LAB') !== '1') {
    throw new RuntimeException('Disposable lab container required');
}
$root = $argv[1] ?? throw new RuntimeException('Vendor/source root required');
$mode = $argv[2] ?? 'matrix';
$foreign = 'SchoolOrg\\Infrastructure\\SchoolMinistryDenormEloquentWriter';
$guard = static function (string $class): void {
    if (str_starts_with($class, 'SchoolOrg\\') && !str_starts_with($class, 'SchoolOrg\\Contracts\\')) {
        throw new RuntimeException('LAB_FOREIGN_CLASS_DENIED');
    }
};
require $root.'/vendor/autoload.php';

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\ServiceProvider;

if ($mode !== 'matrix') {
    if ($mode === 'guard-late') {
        class_exists($foreign);
    }
    if ($mode !== 'control') {
        spl_autoload_register($guard, true, true);
    }
    $app = new Application();
    try {
        $app->make($foreign);
        $outcome = 'resolved';
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'LAB_FOREIGN_CLASS_DENIED') {
            throw $e;
        }
        $outcome = 'denied';
    }
    echo json_encode(['mode'=>$mode, 'outcome'=>$outcome,
        'school_provider_loaded'=>isset($app->getLoadedProviders()['SchoolOrg\\SchoolOrgServiceProvider']),
        'db_calls'=>0], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

final class LabSchoolProvider extends ServiceProvider {
    public function register(): void { $this->app->instance('lab.owner', 'school'); }
}
final class LabGovernmentProvider extends ServiceProvider {
    public function register(): void { $this->app->instance('lab.owner', 'government'); }
}
final class LabUnexpectedPackageProvider extends ServiceProvider {
    public function register(): void { $this->app->instance('lab.unexpected_package', true); }
}

$base = sys_get_temp_dir().'/edufy-architecture-bootstrap-'.bin2hex(random_bytes(8));
mkdir($base, 0700, true);
$results = [];
$check = static function (string $name, bool $passed, array $details = []) use (&$results): void {
    $results[] = ['case'=>$name, 'passed'=>$passed, 'observed'=>$details];
};
$write = static function (string $path, array $data): void {
    if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
    file_put_contents($path, '<?php return '.var_export($data, true).';');
};
$boot = static function (string $path, string $requested, ?string $cachedOwner,
    bool $discoverUnexpected = false, bool $disableDiscovery = false, bool $enforceProfile = false) use ($write): array {
    foreach (['APP_CONFIG_CACHE'=>'config.php', 'APP_PACKAGES_CACHE'=>'packages.php',
        'APP_SERVICES_CACHE'=>'services.php', 'APP_ROUTES_CACHE'=>'routes.php', 'APP_EVENTS_CACHE'=>'events.php'] as $key=>$file) {
        $value = $path.'/bootstrap/cache/'.$file;
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    $provider = $requested === 'school' ? LabSchoolProvider::class : LabGovernmentProvider::class;
    $write($path.'/config/app.php', ['env'=>'testing', 'name'=>'isolated-lab', 'providers'=>[$provider], 'timezone'=>'UTC']);
    if (!is_dir($path.'/bootstrap/cache')) { mkdir($path.'/bootstrap/cache', 0700, true); }
    file_put_contents($path.'/composer.json', json_encode(['extra'=>['laravel'=>['dont-discover'=>$disableDiscovery ? ['*'] : []]]]));
    if ($discoverUnexpected) {
        mkdir($path.'/vendor/composer', 0700, true);
        file_put_contents($path.'/vendor/composer/installed.json', json_encode(['packages'=>[
            ['name'=>'lab/unexpected','extra'=>['laravel'=>['providers'=>[LabUnexpectedPackageProvider::class]]]]]]));
    }
    if ($cachedOwner !== null) {
        $write($path.'/bootstrap/cache/config.php', ['app'=>['env'=>'testing','providers'=>[
            $cachedOwner === 'school' ? LabSchoolProvider::class : LabGovernmentProvider::class]],
            'composition'=>['runtime'=>$cachedOwner]]);
    }
    RegisterProviders::flushState();
    $app = new Application($path);
    (new LoadConfiguration())->bootstrap($app);
    if ($enforceProfile && $app['config']->get('composition.runtime', $requested) !== $requested) {
        return ['rejected_before_provider_registration'=>true];
    }
    (new RegisterProviders())->bootstrap($app);
    $app->boot();
    return ['owner'=>$app['lab.owner'], 'unexpected_package'=>$app->bound('lab.unexpected_package'),
        'cached'=>$app['config_loaded_from_cache'], 'providers'=>array_keys($app->getLoadedProviders())];
};

$cold = $boot($base.'/cold', 'government', null);
$check('cold_selected_provider', $cold['owner'] === 'government' && !$cold['unexpected_package'], $cold);
$wrong = $boot($base.'/wrong-cache', 'government', 'school');
$check('counterexample_wrong_profile_cache_is_used', $wrong['owner'] === 'school' && $wrong['cached'], $wrong);
$denied = $boot($base.'/guarded-cache', 'government', 'school', enforceProfile:true);
$check('cache_identity_guard_rejects_mismatch', $denied['rejected_before_provider_registration'] ?? false, $denied);
foreach (['school','government'] as $profile) {
    $result = $boot($base.'/correct-'.$profile, $profile, $profile, enforceProfile:true);
    $check('separate_cache_'.$profile, $result['owner'] === $profile, $result);
}
$injected = $boot($base.'/package-open', 'government', null, discoverUnexpected:true);
$check('counterexample_auto_discovery_adds_provider', $injected['unexpected_package'], $injected);
$closed = $boot($base.'/package-closed', 'government', null, discoverUnexpected:true, disableDiscovery:true);
$check('explicit_discovery_closes_package_set', !$closed['unexpected_package'] && $closed['owner'] === 'government', $closed);
foreach (['control'=>'resolved', 'guard-early'=>'denied', 'guard-late'=>'resolved'] as $mode=>$expected) {
    $proc = proc_open([PHP_BINARY,__FILE__,$root,$mode], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($proc) !== 0) { throw new RuntimeException($err); }
    $result = json_decode($out, true, flags:JSON_THROW_ON_ERROR);
    $check('foreign_class_'.$mode, $result['outcome'] === $expected && !$result['school_provider_loaded'], $result);
}
echo json_encode(['php'=>PHP_VERSION, 'laravel'=>Application::VERSION,
    'scope'=>'Framework mechanisms; synthetic providers, no Edufy boot/DB, tmpfs destroyed with container',
    'cases'=>$results], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit(array_filter($results, static fn(array $r):bool => !$r['passed']) === [] ? 0 : 1);
