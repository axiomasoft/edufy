<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Runtime\Service;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/** A run-owned temp base path and a chassis application for tests that exercise /ready, metrics and logging. */
trait BootsRuntimeApp
{
    private string $base;

    protected function setUp(): void
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z0-9][a-z0-9_]{2,40}$/D', $run) !== 1) {
            self::fail('TEST_RUN_ID (^[a-z0-9][a-z0-9_]{2,40}$) is required: runtime tests write only to a run-owned temp dir.');
        }
        $this->base = sys_get_temp_dir().'/edufy-runtime-'.$run.'/'.bin2hex(random_bytes(4));
        foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/views', 'storage/logs'] as $dir) {
            mkdir($this->base.'/'.$dir, 0o755, true);
        }
        putenv('APP_KEY=base64:'.base64_encode(str_repeat('k', 32)));
        putenv('APP_DEBUG=false');
        putenv('APP_ENV=testing');
    }

    protected function tearDown(): void
    {
        foreach (['APP_KEY', 'APP_DEBUG', 'APP_ENV'] as $env) {
            putenv($env);
        }
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        $this->rmTree(dirname($this->base));
    }

    private function app(string $id = 'demo'): Application
    {
        $app = Service::configure(basePath: $this->base, id: $id)->create();
        $app->make(HttpKernel::class)->bootstrap();

        return $app;
    }

    /** @param array<string, string> $server */
    private function get(Application $app, string $uri, array $server = []): Response
    {
        return $app->make(HttpKernel::class)->handle(Request::create($uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json'] + $server));
    }

    private function rmTree(string $path): void
    {
        if (! is_dir($path) || ! str_contains($path, '/edufy-runtime-')) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
