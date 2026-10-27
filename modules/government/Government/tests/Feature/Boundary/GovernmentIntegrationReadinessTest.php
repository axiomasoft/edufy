<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
use Government\Infrastructure\SchoolFacts\DeliveredGovernmentSchoolFacts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Composition and dry-run checks; real transport receipts live in GovernmentSchoolDeliveryTest. */
final class GovernmentIntegrationReadinessTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-0000000008a1';

    private const string YEAR = '01920000-0000-7000-8000-0000000008b1';

    private bool $backfillIoAttempted = false;

    public function test_manifests_declare_both_event_edges_and_the_backfill_operation(): void
    {
        $root = dirname($this->app->basePath(), 2);
        $government = json_decode(file_get_contents($root.'/apps/government/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $school = json_decode(file_get_contents($root.'/apps/school/service.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains(SchoolFactsConsumer::NAME, $school['provides']['events']);
        self::assertContains(SchoolFactsConsumer::NAME, $government['consumes']['events']);
        self::assertContains('gov.school.jurisdiction_changed', $government['provides']['events']);
        self::assertContains('gov.school.jurisdiction_changed', $school['consumes']['events']);
        self::assertContains('school.facts.read', $school['provides']['http']);
        self::assertContains('school.facts.read', $government['consumes']['http']);
        foreach (['school' => SchoolFactsConsumer::NAME, 'government' => 'gov.school.jurisdiction_changed'] as $producer => $name) {
            $schema = json_decode(file_get_contents($root.'/contracts/'.$producer.'/events/'.$name.'/v1.schema.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($producer, $schema['properties']['producer']['const']);
            self::assertSame($name, $schema['properties']['name']['const']);
            self::assertSame(1, $schema['properties']['version']['const']);
        }
    }

    public function test_delivery_subscription_and_local_reader_are_bound_without_foreign_modules(): void
    {
        self::assertInstanceOf(DeliveredGovernmentSchoolFacts::class, app(GovernmentSchoolFacts::class));
        $registry = app(EventRegistry::class);
        self::assertContains(SchoolFactsConsumer::NAME, array_column($registry->all(), 'name'));
        self::assertContains('school.jurisdiction_projection', $registry->definition('gov.school.jurisdiction_changed', 1)['subscribers']);
        self::assertIsCallable($registry->subscriber(SchoolFactsConsumer::CONSUMER_KEY));
        self::assertFalse(class_exists('Analytics\\Infrastructure\\Messaging\\SchoolFactsPublisher'));
    }

    #[DataProvider('forms')]
    public function test_dry_run_prints_each_validated_request_without_resolving_backfill_or_sql(string $form, array $extra, array $payload): void
    {
        $this->forbidBackfillIo();
        $field = match ($form) {
            'daily_dashboard' => 'day', 'academic_year' => 'date', default => 'snapshot_date',
        };
        $first = ['school_id' => self::SCHOOL, 'form' => $form, $field => '2026-10-10'] + $payload;
        $second = array_replace($first, [$field => '2026-10-11']);
        $this->artisan('government:facts:backfill', $this->backfillOptions() + ['--form' => $form] + $extra)
            ->expectsOutput(json_encode($first, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
            ->expectsOutput(json_encode($second, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
            ->assertSuccessful();
    }

    public function test_imported_school_metadata_never_grants_government_publication(): void
    {
        $this->expectException(LogicException::class);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            new class(app(TenantContext::class), app(EventRegistry::class), []) extends DomainEvent
            {
                public static function name(): string
                {
                    return SchoolFactsConsumer::NAME;
                }
            };
        });
    }

    public function test_government_schedules_the_existing_outbox_transport_each_minute(): void
    {
        $sweeps = array_values(array_filter(app(Schedule::class)->events(),
            static fn ($event): bool => str_contains($event->command ?? '', 'edufy:outbox:sweep')));
        self::assertCount(1, $sweeps);
        self::assertSame('* * * * *', $sweeps[0]->expression);
        self::assertTrue($sweeps[0]->withoutOverlapping);
    }

    public static function forms(): array
    {
        return [
            'daily' => ['daily_dashboard', ['--min-cell' => '7'], ['min_cell' => 7]],
            'academic year' => ['academic_year', [], []],
            'contingent' => ['contingent_counts', ['--year-start' => '2026-09-01'], ['year_start' => '2026-09-01']],
            'report' => ['report_counts', ['--year-start' => '2026-09-01', '--academic-year-id' => self::YEAR],
                ['year_start' => '2026-09-01', 'academic_year_id' => self::YEAR]],
        ];
    }

    #[DataProvider('invalidOptions')]
    public function test_dry_run_rejects_invalid_inputs_before_any_io(array $invalid): void
    {
        $this->forbidBackfillIo();
        $this->artisan('government:facts:backfill', array_replace($this->backfillOptions(), $invalid))->assertFailed();
        self::assertFalse($this->backfillIoAttempted);
    }

    public static function invalidOptions(): array
    {
        return [
            'invalid school' => [['--school' => 'school']],
            'unsupported form' => [['--form' => 'unknown']],
            'invalid date' => [['--from' => '2026-02-31']],
            'reversed range' => [['--to' => '2026-10-09']],
            'invalid threshold' => [['--min-cell' => '0']],
            'missing year start' => [['--form' => 'contingent_counts']],
            'year start after snapshot' => [['--form' => 'contingent_counts', '--year-start' => '2026-10-11']],
            'missing report year' => [['--form' => 'report_counts', '--year-start' => '2026-09-01']],
        ];
    }

    private function backfillOptions(): array
    {
        return ['--school' => self::SCHOOL, '--from' => '2026-10-10', '--to' => '2026-10-11', '--dry-run' => true];
    }

    private function forbidBackfillIo(): void
    {
        $refuse = function (): never {
            $this->backfillIoAttempted = true;

            throw new LogicException('Dry run attempted SQL or resolved the checkpoint writer and school client.');
        };
        $this->app->bind(SchoolFactsBackfill::class, $refuse);
        DB::connection()->beforeExecuting($refuse);
    }
}
