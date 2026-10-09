<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

final class LoadRuntimeConfiguration extends LoadConfiguration
{
    public static function alwaysUse(?\Closure $alwaysUseConfig): void
    {
        throw new CapabilityUnavailable('runtime.di.contextual.registration', 'unselected', 'static_configuration_not_admitted');
    }

    protected function loadConfigurationFiles(Application $app, Repository $repository)
    {
        foreach ($this->getBaseConfiguration() as $name => $config) {
            $repository->set($name, $config);
        }
        $composition = $app->make(CompositionManifest::class);
        foreach ($composition->process()['config'] as $relative) {
            $path = edufy_runtime_path($app->basePath(), $relative);
            if (! is_file($path) || ! str_ends_with($relative, '.php')) {
                throw new \RuntimeException('Unknown runtime configuration file: '.$relative);
            }
            $records = array_filter($composition->records('config'), static fn (array $record): bool => ($record['path'] ?? null) === $relative);
            if (count($records) !== 1) {
                throw new \RuntimeException('Configuration path needs one active record: '.$relative);
            }
            $name = array_values($records)[0]['target'];
            $values = (static fn () => require $path)();
            if (! is_array($values)) {
                throw new \RuntimeException('Runtime config must return an array.');
            }
            // Order is canonical: an owner fragment overrides neutral defaults.
            $repository->set($name, array_replace($repository->get($name, []), $values));
        }
    }

    public function bootstrap(Application $app)
    {
        if (static::$alwaysUseConfig !== null || ! $app instanceof RuntimeApplication) {
            throw new CapabilityUnavailable('runtime.di.contextual.registration', 'unselected', 'static_configuration_not_admitted');
        }
        $app->assertConfigurationBootstrapper($this);
        parent::bootstrap($app);
        $composition = $app->make(CompositionManifest::class);
        $selection = $composition->selection;
        $providers = $composition->configuredProviders();
        if ($app->make('config_loaded_from_cache') && $app['config']->get('app.providers') !== $providers) {
            throw new \RuntimeException('Cached configured providers do not match composition.');
        }
        $app['config']->set('app.providers', $providers);
        $app['config']->set('app.aliases', $composition->process()['aliases']);
        $app['config']->set('view.compiled', $app->storagePath('framework/views'));
        $app['config']->set('cache.prefix', 'edufy:'.$selection->runtime().':'.$selection->process().':');
        $app['config']->set('database.redis.options.prefix', 'edufy:'.$selection->runtime().':');
        $app['config']->set('session.cookie', 'edufy_'.$selection->runtime().'_session');
        foreach ($app['config']->get('filesystems.disks', []) as $name => $disk) {
            if (($disk['driver'] ?? null) === 'local') {
                // Files owns download authorization; framework storage routes are not implicit capabilities.
                $app['config']->set('filesystems.disks.'.$name.'.serve', false);
            }
        }
        if ($selection->runtime() !== 'identity') {
            $app['config']->set('auth.defaults', ['guard' => 'principal', 'passwords' => null]);
            $app['config']->set('auth.guards', ['principal' => ['driver' => 'principal']]);
            $app['config']->set('auth.providers', []);
            $app['config']->set('auth.passwords', []);
        }
    }
}
