<?php

namespace Journal;

use Illuminate\Support\ServiceProvider;
use Journal\Application\Sessions\SynchronizeSessions;
use Journal\Contracts\ClassSessionWriter;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class JournalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: ClassSessionWriter::class, concrete: SynchronizeSessions::class);
        $this->app->bind(abstract: \Timetable\Contracts\ClassSessionWriter::class, concrete: Infrastructure\Timetable\ClassSessionWriter::class);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
