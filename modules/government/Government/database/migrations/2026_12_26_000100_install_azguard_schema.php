<?php

declare(strict_types=1);

use AzGuard\Schema\AzGuardSchemaSets;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $schema = DB::connection()->scalar('SELECT current_schema()');
        if (config('packman.schema.auto_load_migrations') !== false || $schema !== 'government') {
            throw new LogicException('AzGuard requires host-managed migrations on the government schema.');
        }
        foreach (app('migrator')->paths() as $path) {
            if (preg_match('~/(?:vendor/axiomasoft/|\.private/)azguard~i', str_replace('\\', '/', $path)) === 1) {
                throw new LogicException('AzGuard package migrations must stay outside the Laravel migrator.');
            }
        }
        foreach ($this->packageMigrations() as $file) {
            (require $file)->up();
        }
    }

    public function down(): void
    {
        $schema = DB::connection()->scalar('SELECT current_schema()');
        if ($schema !== 'government') {
            throw new LogicException('AzGuard teardown requires the government schema.');
        }
        foreach (array_reverse($this->packageMigrations()) as $file) {
            (require $file)->down();
        }
    }

    /** @return list<string> */
    private function packageMigrations(): array
    {
        $files = [];
        foreach ((new AzGuardSchemaSets)->sets() as $set) {
            foreach (glob($set->path.'/*.php') ?: [] as $path) {
                $files[basename($path)] = $path;
            }
        }
        if ($files === []) {
            throw new LogicException('Unexpected AzGuard migration inventory.');
        }
        ksort($files);

        return array_values($files);
    }
};
