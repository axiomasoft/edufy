<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual Government -> Platform HTTP apps and runtime LOGINs; School acknowledgement input is a fixture. */
final class DirectorySnapshotOwnerTest extends ServiceTestCase
{
    private ?OwnerApplications $owners = null;

    private array $oldEnvironment = [];

    protected function tearDown(): void
    {
        $this->owners?->stop();
        foreach ($this->oldEnvironment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_platform_directory_outage_empty_ack_and_recovery_preserve_generation_custody(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->owners = new OwnerApplications;
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('platform', [['caller' => 'government', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['platform.lifecycle_school_directory.read']]], ['PLATFORM_GOVERNMENT_ACK_DIRECTORY_CREDENTIAL_SHA256' => hash('sha256', $secret)]);
        config(['government.lifecycle_school_directory.url' => $url, 'government.lifecycle_school_directory.credential.secret' => $secret]);
        foreach (['GOVERNMENT_PLATFORM_URL' => $url, 'GOVERNMENT_PLATFORM_ACK_DIRECTORY_CREDENTIAL' => $secret] as $key => $value) {
            $this->oldEnvironment[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        $this->assertInstanceOf(HttpAcknowledgedLifecycleSchoolDirectory::class, app(LifecycleSchoolDirectory::class));
        $this->assertFalse(class_exists('Platform\\Domain\\Models\\LifecycleCommand'), 'Platform code stays in its own process');
        $this->unavailable();
        $first = $this->generation();
        $a = (string) Str::uuid7();
        $b = (string) Str::uuid7();
        $this->acknowledge([$b, $a]);
        $this->assertSame([$b, $a], app(LifecycleSchoolDirectory::class)->schoolIds());
        // No local jurisdiction pairs: this proves directory/runtime behavior without claiming School facts acceptance.
        $this->assertSame(0, app(RebuildMinistryStatsDailyJob::class)->run(new DateTimeImmutable('2026-10-12')));
        $first->refresh();
        $this->assertSame(['complete', [$a, $b], ['last_school' => $b]], [$first->status, $first->school_ids_snapshot, $first->checkpoint]);

        $this->acknowledge([]);
        $this->unavailable();
        $second = $this->generation();
        $this->assertNotSame($first->id, $second->id);
        $c = (string) Str::uuid7();
        $this->acknowledge([$c]);
        $this->assertSame(0, app(RebuildMinistryStatsDailyJob::class)->run(new DateTimeImmutable('2026-10-12')));
        $second->refresh();
        $this->assertSame(['complete', [$c]], [$second->status, $second->school_ids_snapshot]);
        $this->assertSame([$a, $b], $first->refresh()->school_ids_snapshot);

        config(['government.lifecycle_school_directory.credential.secret' => bin2hex(random_bytes(24))]);
        $this->expectException(CapabilityUnavailable::class);
        app(LifecycleSchoolDirectory::class)->schoolIds();
    }

    private function acknowledge(array $schools): void
    {
        $result = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/government-directory.php', ['schools' => $schools]);
        $this->assertSame('platform_runtime', $result['login']);
        fwrite(STDOUT, 'Government directory snapshot '.json_encode($result, JSON_THROW_ON_ERROR)."\n");
    }

    private function unavailable(): void
    {
        try {
            app(RebuildMinistryStatsDailyJob::class)->run(new DateTimeImmutable('2026-10-12'));
            $this->fail('An unavailable directory must not complete a generation.');
        } catch (CapabilityUnavailable $e) {
            $this->assertSame('platform', $e->owner);
        }
        $generation = $this->generation();
        $this->assertSame(['building', null, null], [$generation->status, $generation->school_ids_snapshot, $generation->checkpoint]);
    }

    private function generation(): GovProjectionGeneration
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => GovProjectionGeneration::query()->latest('id')->firstOrFail());
    }
}
