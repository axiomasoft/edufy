<?php
namespace Files;
class FilesServiceProvider { public function boot() {
foreach ([] as $v):
null;
$this->app->make(\Platform\Contracts\TenantSqlOwnerExemptions::class)->register(exemption: new \Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
endforeach;
} }
