<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Contours;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Domain\Models\GovSchoolFactBackfill;
use Government\Domain\Models\GovSchoolFactInput;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
use Illuminate\Support\Str;

/** P5.8: a closed School still serves a local report, and only while that envelope carries as_of. */
final class SchoolUnavailableLocalReadContourTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-0000000008a1';

    private const string YEAR = '01920000-0000-7000-8000-0000000008b1';

    private const string DAY = '2026-10-10';

    private const string AS_OF = '2026-10-11T02:00:00.000+00:00';

    /** @var array<string, string|false> */
    private array $schoolEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        foreach (['GOVERNMENT_SCHOOL_URL', 'GOVERNMENT_SCHOOL_CREDENTIAL'] as $key) {
            $this->schoolEnv[$key] = getenv($key);
        }
        // Nothing listens here. The report read must not need this endpoint.
        putenv('GOVERNMENT_SCHOOL_URL=http://127.0.0.1:9');
        putenv('GOVERNMENT_SCHOOL_CREDENTIAL='.str_repeat('b', 32));
    }

    protected function tearDown(): void
    {
        foreach ($this->schoolEnv as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        parent::tearDown();
    }

    public function test_unavailable_school_reads_local_facts_with_freshness(): void
    {
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturn(5);
        $this->app->instance(SettingsPort::class, $settings);
        $this->app->forgetInstance(AggregateSuppressor::class);

        $this->school(function (): void {
            $fresh = $this->withSourceCoverage($this->factsEnvelope());
            self::assertSame('applied', $this->deliver($fresh));

            try {
                app(SchoolFactsBackfill::class)->run([
                    'school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5,
                ]);
                self::fail('A closed School endpoint must not complete a backfill.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('government.school.facts.backfill', $error->operation);
                self::assertSame('school', $error->owner);
                self::assertSame('wire:unavailable', $error->reason);
            }
            self::assertNull(GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole()->completed_at);

            $facts = app(GovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY);
            self::assertSame(4, $facts['staff_active_count']);
            self::assertSame(self::AS_OF, $facts['source_provenance']['as_of']);
            self::assertSame('complete', $facts['source_provenance']['completeness']);
            self::assertSame(1, $facts['source_provenance']['generation']);

            $unfresh = $fresh;
            $unfresh['meta']['as_of'] = null;
            $unfresh['meta']['generation'] = 2;
            $unfresh['meta']['computed_at'] = '2026-10-12T10:00:00.000+00:00';
            self::assertSame('applied', $this->deliver($unfresh));
            try {
                app(GovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY);
                self::fail('A local envelope without freshness must not be selected while School is down.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('government.school.fact_inputs.daily_dashboard', $error->operation);
                self::assertSame('school', $error->owner);
                self::assertSame('local_facts_incomplete', $error->reason);
            }
            self::assertNull(GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole()->completed_at);
            $stored = json_decode((string) GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->sole()->result, true, flags: JSON_THROW_ON_ERROR);
            self::assertNull($stored['meta']['as_of']);
            self::assertSame(2, $stored['meta']['generation']);
        });
    }

    private function school(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), $callback);
    }

    private function deliver(array $result): string
    {
        return app(SchoolFactsConsumer::class)->handle($this->event($result));
    }

    private function event(array $result): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), SchoolFactsConsumer::NAME, 1, new DateTimeImmutable('2026-10-12T09:00:00Z'),
            self::SCHOOL, ['type' => 'system', 'id' => null], $result);
    }

    /** @return array{facts: array<string, mixed>, meta: array<string, mixed>} */
    private function factsEnvelope(int $generation = 1): array
    {
        return ['facts' => ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => null,
            'students_active_by_class' => [self::YEAR => null], 'classes_count' => 1, 'staff_active_count' => 4],
            'meta' => ['school_id' => self::SCHOOL, 'period' => ['from' => self::DAY, 'to' => self::DAY],
                'form' => 'daily_dashboard', 'source_version' => 'school.government_school_facts/1', 'as_of' => self::AS_OF,
                'computed_at' => '2026-10-12T09:00:00.000+00:00', 'completeness' => 'partial', 'revision' => 'sha256:'.str_repeat('a', 64),
                'generation' => $generation, 'suppression' => ['min_cell' => 5, 'cells' => []]]];
    }

    /** @param array{facts: array<string, mixed>, meta: array<string, mixed>} $result */
    private function withSourceCoverage(array $result): array
    {
        $result['meta']['completeness'] = 'complete';
        foreach (['journal', 'contingent', 'school_org'] as $source) {
            $result['meta']['source_coverage'][$source] = [
                'school_id' => self::SCHOOL, 'period' => $result['meta']['period'], 'completeness' => 'complete',
                'source_revision' => 'sha256:'.hash('sha256', 'test-only-'.$source), 'facts_revision' => $result['meta']['revision'],
            ];
        }

        return $result;
    }
}
