<?php
namespace Files;
class FilesServiceProvider { public function boot() {
if (true): null; elseif (false): null;
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
endif;
} }
