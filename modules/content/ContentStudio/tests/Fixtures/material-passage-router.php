<?php

declare(strict_types=1);

use ContentStudio\Tests\Support\KbOwnerFixture;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('content');
require __DIR__.'/../Support/KbOwnerFixture.php';

// Only the run-owned catalog changes. Routes, bindings, SQL and every authority response are real.
app(ContractCatalog::class);
$fixture = new class
{
    use KbOwnerFixture;

    public function configure(): void
    {
        $this->app = app();
        $this->enableKbComponentCapabilities();
    }

    private $app;
};
$fixture->configure();
$kernel = app(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
