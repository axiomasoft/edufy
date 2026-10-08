<?php
namespace Files;
if (false):
class FilesServiceProvider { public function boot() {
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
} }
endif;