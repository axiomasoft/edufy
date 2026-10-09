<?php

declare(strict_types=1);

namespace App\Console\Commands;

use AzGuard\Context\AuthorizationContext;
use AzGuard\Context\AuthorizationContextManager;
use Identity\Contracts\BootstrapAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;
use RuntimeException;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Contracts\TerritoryReader;
use Throwable;

final class BootstrapCommand extends Command
{
    protected $signature = 'edufy:bootstrap
        {--admin-email= : Email of the first platform administrator}
        {--country= : Existing country code}
        {--region= : Existing region code}
        {--school-key= : Stable public school key}
        {--credential-file= : Path to a 0600 file containing the initial credential}
        {--school-name= : Display name for a new school}
        {--fail-after= : Test-only fault point: admin or school}';

    protected $description = 'Create the first platform administrator and school after reference seeding';

    public function handle(
        BootstrapAdmin $admins,
        SchoolOnboarder $schools,
        TerritoryReader $territories,
        TenantContext $tenant,
        AuthorizationContextManager $contexts,
    ): int {
        try {
            $email = $this->requiredOption('admin-email');
            $country = strtoupper($this->requiredOption('country'));
            $region = strtoupper($this->requiredOption('region'));
            $schoolKey = $this->requiredOption('school-key');
            $credentialPath = $this->requiredOption('credential-file');
            $schoolName = $this->option('school-name');
            $fault = $this->option('fail-after');

            if (! preg_match('/^[A-Z]{2}$/D', $country)
                || ! preg_match('/^[A-Z]{2}-[A-Z0-9]{2,20}$/D', $region)) {
                throw new RuntimeException('Country or region code has an invalid format.');
            }
            if ($fault !== null && (! app()->environment('testing') || ! in_array($fault, ['admin', 'school'], true))) {
                throw new RuntimeException('--fail-after is available only in isolated tests.');
            }
            $credential = $this->readCredential($credentialPath);
            $schoolId = $tenant->runPlatform(function () use (
                $admins, $schools, $territories, $contexts, $email, $credential,
                $country, $region, $schoolKey, $schoolName, $fault,
            ): string {
                return DB::transaction(function () use (
                    $admins, $schools, $territories, $contexts, $email, $credential,
                    $country, $region, $schoolKey, $schoolName, $fault,
                ): string {
                    DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['edufy-first-bootstrap']);

                    $territory = $territories->activePair(countryCode: $country, regionCode: $region);
                    if ($territory === null) {
                        throw new RuntimeException('Reference country and region are missing or inactive. Run db:seed first.');
                    }

                    $actorId = $admins->ensure(email: $email, credential: $credential);
                    if ($fault === 'admin') {
                        throw new RuntimeException('Injected fault after admin.');
                    }

                    $previous = $contexts->current(panelId: 'admin');
                    $contexts->set(new AuthorizationContext(
                        panelId: 'admin', contextType: 'country', contextId: $territory->countryId,
                    ));

                    try {
                        $schoolId = $schools->ensure(
                            actorId: $actorId,
                            countryCode: $country,
                            regionCode: $region,
                            schoolKey: $schoolKey,
                            name: $schoolName,
                        );
                        if ($fault === 'school') {
                            throw new RuntimeException('Injected fault after school.');
                        }

                        return $schoolId;
                    } finally {
                        $previous === null
                            ? $contexts->clear(panelId: 'admin')
                            : $contexts->set($previous);
                    }
                });
            });

            $this->info("Bootstrap complete: school {$schoolId}.");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function requiredOption(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("--{$name} is required.");
        }

        return trim($value);
    }

    private function readCredential(string $path): string
    {
        if (is_link($path) || ! is_file($path) || ! is_readable($path)
            || (fileperms($path) & 0777) !== 0600
            || fileowner($path) !== posix_geteuid()) {
            throw new RuntimeException('Credential file must be a readable, current-user-owned regular file with mode 0600.');
        }

        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            throw new RuntimeException('Unable to read credential file.');
        }

        return rtrim($contents, "\r\n");
    }
}
