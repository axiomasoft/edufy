<?php
namespace Files;
declare(ticks=1):
class FilesServiceProvider { public function boot() {
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
} }
enddeclare;