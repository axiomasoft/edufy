<?php
namespace Files;
class FilesServiceProvider { public function boot() {
for ($i=0; $i<0; ++$i):
null;
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
endfor;
} }
