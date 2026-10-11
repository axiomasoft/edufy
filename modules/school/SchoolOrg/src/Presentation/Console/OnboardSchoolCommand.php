<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Console;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SchoolOrg\Contracts\SchoolOnboarder;
use Throwable;

/**
 * A2.5: school-owned half of the former root `edufy:bootstrap`. Onboards a school by its stable key on behalf of
 * an actor (the account id printed by `identity:first-admin`); idempotent by school key, never rewrites an existing
 * school. Territory and creation authority come from SchoolOnboarder's own ports (Government territory reader,
 * Identity creation authorizer). Prints `school_id=<uuid>` for tools/bin/install.
 */
final class OnboardSchoolCommand extends Command
{
    protected $signature = 'school:onboard
        {--actor-id= : Account id of the onboarding platform administrator}
        {--country= : Existing country code}
        {--region= : Existing region code}
        {--school-key= : Stable public school key}
        {--school-name= : Display name for a new school}
        {--fail-after= : Test-only fault point: school}';

    protected $description = 'Onboard a school by its stable key (idempotent, owner: school)';

    public function handle(SchoolOnboarder $schools, TenantContext $tenant): int
    {
        try {
            $actorId = $this->requiredOption('actor-id');
            $country = strtoupper($this->requiredOption('country'));
            $region = strtoupper($this->requiredOption('region'));
            $schoolKey = $this->requiredOption('school-key');
            $schoolName = $this->option('school-name');
            $fault = $this->option('fail-after');

            if (! preg_match('/^[A-Z]{2}$/D', $country)
                || ! preg_match('/^[A-Z]{2}-[A-Z0-9]{2,20}$/D', $region)) {
                throw new RuntimeException('Country or region code has an invalid format.');
            }
            if ($fault !== null && (! app()->environment('testing') || $fault !== 'school')) {
                throw new RuntimeException('--fail-after is available only in isolated tests.');
            }

            $schoolId = $tenant->runFor(TenantKey::platform(), fn (): string => DB::transaction(function () use ($schools, $actorId, $country, $region, $schoolKey, $schoolName, $fault): string {
                DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['edufy-school-onboard']);
                $schoolId = $schools->ensure(
                    actorId: $actorId,
                    countryCode: $country,
                    regionCode: $region,
                    schoolKey: $schoolKey,
                    name: is_string($schoolName) && $schoolName !== '' ? $schoolName : null,
                );
                if ($fault === 'school') {
                    throw new RuntimeException('Injected fault after school.');
                }

                return $schoolId;
            }));

            $this->line("school_id={$schoolId}");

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
}
