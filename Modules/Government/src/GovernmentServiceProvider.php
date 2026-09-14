<?php

namespace Government;

use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\SettingsScopeRegistrar;
use SchoolOrg\Contracts\SchoolReader;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class GovernmentServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Relation::morphMap(['org_countries' => Country::class, 'org_regions' => Region::class]);
        $settings = $this->app->make(SettingsScopeRegistrar::class);
        foreach (['country' => Country::class, 'region' => Region::class] as $level => $model) {
            $settings->registerScope(level: $level, authorize: function (?string $id, ?string $schoolId, bool $platform) use ($level, $model): bool {
                if ($id === null || ! $model::query()->whereKey($id)->exists()) {
                    return false;
                }

                return $platform || ($schoolId !== null && ($this->app->make(SchoolReader::class)->get(schoolId: $schoolId)[$level.'_id'] ?? null) === $id);
            });
        }
        $settings->registerParents(level: 'region', parents: function (string $id): array {
            $query = Region::query();
            if (DB::transactionLevel() > 0) {
                $query->sharedLock();
            }

            return ['country' => $query->findOrFail($id)->country_id];
        });
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
