<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration)
    ->addPathToScan(__DIR__.'/bootstrap', isDev: false)
    ->addPathToScan(__DIR__.'/tests', isDev: true)
    ->ignoreErrorsOnPackage('edufy/kernel', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('edufy/runtime', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('edufy/outbox', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('edufy/wire', [ErrorType::UNUSED_DEPENDENCY]);
