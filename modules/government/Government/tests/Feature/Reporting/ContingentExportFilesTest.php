<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Government\Application\Ports\Files\StoreGeneratedFile;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Reporting\ContingentExportPublisher;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovContingentExport;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Tests\Fixtures\SyntheticAnnualSource;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Export bytes are handed to Files and bound to a gov_contingent_exports row; Government keeps no bytes.
 * Files asks government.visibility.check on every download and the answer is the authorization at that moment:
 * a revoked permission or a school transferred to another ministry denies an export released earlier.
 */
final class ContingentExportFilesTest extends ServiceTestCase
{
    private string $secret = 'government-files-visibility-secret-32b';

    public bool $allow = true;

    /** @var array<string, string> */
    public array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        config()->set('government.wire.credentials', [[
            'caller' => 'files', 'sha256' => hash('sha256', $this->secret),
            'operations' => ['government.visibility.check'], 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_download_visibility_follows_current_government_authorization(): void
    {
        [$school, $official, $actor, $ministry, $other] = $this->world();

        $export = app(ContingentExportPublisher::class)->publish($school, $official, $ministry, 'official-credential');
        $this->assertSame([
            'school' => $school, 'type' => 'contingent_export', 'id' => $export->id, 'credential' => 'official-credential',
            'sha256' => $export->sha256, 'content_type' => 'text/csv',
        ], array_diff_key($this->stored, ['file' => 1]));
        $this->assertSame($this->stored['file'], app(TenantContext::class)->runFor(new TenantKey('school', $school),
            fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $school)->whereKey($export->id)->value('file_id')));

        $this->assertTrue($this->visible($school, 'contingent_export', $export->id, $official));
        $this->assertFalse($this->visible($school, 'submission', $export->id, $official), 'another object type');
        $this->assertFalse($this->visible((string) Str::uuid7(), 'contingent_export', $export->id, $official), 'another school');
        $this->wire(['type' => 'school', 'owner' => 'government', 'id' => $school, 'purpose' => 'downloads.authorize'],
            ['object_type' => 'contingent_export', 'object_id' => $export->id, 'account_id' => $official])->assertForbidden();

        $this->allow = false;
        $this->assertFalse($this->visible($school, 'contingent_export', $export->id, $official), 'permission revoked after release');
        $this->allow = true;
        $this->assertTrue($this->visible($school, 'contingent_export', $export->id, $official));

        $source = app(AnnualReportSource::class);
        $source->available = false;
        $this->assertFalse($this->visible($school, 'contingent_export', $export->id, $official), 'unknown or revoked source receipt closes existing Files disclosure');
        $source->available = true;

        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $school, newMinistryId: $other, actorId: $actor, effectiveFrom: now('UTC')->toDateString()));
        $this->assertFalse($this->visible($school, 'contingent_export', $export->id, $official), 'school left the ministry');
    }

    private function visible(string $school, string $type, string $id, string $account): bool
    {
        $purpose = 'downloads.authorize.file_'.str_replace('-', '', $this->stored['file']).'.sha256_'.$this->stored['sha256'];
        $response = $this->wire(['type' => 'government', 'owner' => 'government', 'id' => $school, 'purpose' => $purpose],
            ['object_type' => $type, 'object_id' => $id, 'account_id' => $account]);
        $response->assertOk();
        $this->assertSame(1, $response->json('data.result.revision'));

        return $response->json('data.result.visible');
    }

    /** @return array{string, string, string, string, string} */
    private function world(): array
    {
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $actor = $accounts[0];
        $official = $accounts[1] ?? $accounts[0];
        $school = (string) Str::uuid7();
        $ministry = Ministry::factory()->create()->id;
        $other = Ministry::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: '2026-01-01'));

        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'gov.contingent_export_format' => 'csv',
            'gov.contingent_wave_rollout_date' => '2026-01-01',
            default => null,
        });
        $this->app->instance(SettingsPort::class, $settings);
        $test = $this;
        $this->app->instance(MinistryAuthorization::class, new class($test) implements MinistryAuthorization
        {
            public function __construct(private ContingentExportFilesTest $test) {}

            public function grants(string $userId, string $panelId, string $permission): bool
            {
                return $this->test->allow;
            }

            public function isPlatformAdmin(string $userId): bool
            {
                return false;
            }

            public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
            {
                return $operation();
            }
        });
        $this->app->instance(StoreGeneratedFile::class, new class($test) implements StoreGeneratedFile
        {
            public function __construct(private ContingentExportFilesTest $test) {}

            public function create(string $schoolId, string $purpose, string $contentType, string $sha256, int $sizeBytes, string $operationId): string
            {
                $this->test->stored = ['school' => $schoolId, 'sha256' => $sha256, 'content_type' => $contentType, 'file' => $operationId];

                return $operationId;
            }

            public function write(string $fileId, string $bytes): void
            {
                $this->test->assertSame($this->test->stored['sha256'], hash('sha256', $bytes));
            }

            public function attach(string $schoolId, string $fileId, string $attachableType, string $attachableId, string $actorCredential, string $operationId): void
            {
                $this->test->stored = ['school' => $schoolId, 'type' => $attachableType, 'id' => $attachableId, 'credential' => $actorCredential,
                    'sha256' => $this->test->stored['sha256'], 'content_type' => $this->test->stored['content_type'], 'file' => $fileId];
            }
        });

        SyntheticAnnualSource::publish([$school => SyntheticAnnualSource::bundle($school, $ministry)]);

        return [$school, $official, $actor, $ministry, $other];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $payload
     */
    private function wire(array $scope, array $payload): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/visibility/check', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => null, 'scope' => $scope, 'reason' => null, 'payload' => $payload,
        ]);
    }
}
