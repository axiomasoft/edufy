<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Application\Scaffold\ScaffoldModule;
use Platform\Infrastructure\Composition\OwnerAdmission;

final class MakeModuleCommand extends Command
{
    /** @var string */
    protected $signature = 'make:module {name : PascalCase module name}';

    /** @var string */
    protected $description = 'Create an Edufy module skeleton. Registry/Deptrac bootstrap remains manual.';

    public function __construct(private readonly ScaffoldModule $scaffoldModule)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        OwnerAdmission::require('platform.console.makemodulecommand');
        $name = (string) $this->argument(key: 'name');
        $result = $this->scaffoldModule->handle(
            name: $name,
            projectRoot: base_path(),
            registerHostBootstrap: true,
        );

        $this->components->warn("Module {$result->name} skeleton is incomplete until registry bootstrap.");

        foreach ($result->remainingSteps as $step) {
            $this->line("  - {$step}");
        }

        return self::SUCCESS;
    }
}
