<?php

namespace SchoolOrg;

use Illuminate\Support\ServiceProvider;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Infrastructure\ClassSubjectStudentEloquentReader;
use SchoolOrg\Infrastructure\HomeroomClassEloquentReader;
use SchoolOrg\Infrastructure\SchoolClassEloquentReader;
use SchoolOrg\Infrastructure\SchoolEloquentReader;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class SchoolOrgServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: ClassSubjectStudentReader::class, concrete: ClassSubjectStudentEloquentReader::class);
        $this->app->bind(abstract: HomeroomClassReader::class, concrete: HomeroomClassEloquentReader::class);
        $this->app->bind(abstract: SchoolReader::class, concrete: SchoolEloquentReader::class);
        $this->app->bind(abstract: SchoolClassReader::class, concrete: SchoolClassEloquentReader::class);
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
