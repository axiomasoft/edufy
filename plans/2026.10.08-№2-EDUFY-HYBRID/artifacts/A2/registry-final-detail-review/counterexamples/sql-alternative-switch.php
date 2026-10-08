<?php
namespace Files;
class FilesServiceProvider { public function boot() {
switch (0): case 1: null;
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
break; endswitch;
} }
