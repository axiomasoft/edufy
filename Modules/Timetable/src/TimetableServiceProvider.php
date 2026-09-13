<?php

namespace Timetable;

use Illuminate\Support\ServiceProvider;
use Timetable\Application\TimetableWriter;
use Timetable\Contracts\TimetableWriter as TimetableWriterContract;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class TimetableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(abstract: TimetableWriterContract::class, concrete: TimetableWriter::class);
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
