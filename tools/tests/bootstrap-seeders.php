<?php

declare(strict_types=1);

/** Exercise the legacy seed entrypoint without running seeders against a database. */
use Database\Seeders\DatabaseSeeder;

$root = dirname(__DIR__, 2);
require $root.'/tools/vendor/autoload.php';
require $root.'/database/seeders/DatabaseSeeder.php';

$probe = new class extends DatabaseSeeder
{
    /** @var list<class-string> */
    public array $seeders = [];

    public function call($class, $silent = false, array $parameters = [])
    {
        array_push($this->seeders, ...(is_array($class) ? $class : [$class]));

        return $this;
    }
};
$probe->run();
$expected = [
    'Platform\\Database\\Seeders\\SetScopeLevelsSeeder',
    'Database\\Seeders\\SetDefinitionsSeeder',
    'AiCore\\Database\\Seeders\\AiAgentsSeeder',
    'Government\\Database\\Seeders\\TerritoryReferenceSeeder',
];
if ($probe->seeders !== $expected || count(array_filter($probe->seeders, static fn (string $seeder): bool => str_starts_with($seeder, 'Tests\\'))) > 0) {
    throw new RuntimeException('Bootstrap must seed each production catalog once without a Tests fixture dependency.');
}
echo "bootstrap-seeders: four production catalogs, one scope seed, no Tests fixture dependency\n";
