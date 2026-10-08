<?php

declare(strict_types=1);

namespace App\Runtime;

final class CompileRouteCache extends \Illuminate\Foundation\Console\RouteCacheCommand
{
    protected $signature = 'runtime:compile-routes';

    public function handle()
    {
        if (! $this->laravel->selection->isBuild()) {
            throw new \RuntimeException('Cache compilation requires the explicit build runner.');
        }
        $routes = $this->getFreshApplicationRoutes();
        if (count($routes) === 0) {
            return 0;
        }
        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }
        $this->laravel->cacheIdentity->write('routes', $this->buildRouteCacheFile($routes));

        return 0;
    }
}
