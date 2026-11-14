<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\Tenancy\BelongsToRelatedTenant;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Kernel\Tenancy\RelatedTenantRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PHPUnit\Framework\TestCase;

final class TenantQueryBuilderTest extends TestCase
{
    private const SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const SCHOOL_B = '01920000-0000-7000-8000-0000000000b2';

    private PostgresConnection $connection;

    private TenantContextResolver $tenant;

    protected function setUp(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $container->instance(TenantContext::class, $this->tenant = new TenantContextResolver);
        $this->connection = new class(static fn () => throw new LogicException('A SQL compilation test must not connect.'), 'unused', '', ['driver' => 'pgsql']) extends PostgresConnection
        {
            protected function escapeString($value)
            {
                return "'".str_replace("'", "''", (string) $value)."'";
            }
        };
        $resolver = new ConnectionResolver(['testing' => $this->connection]);
        $resolver->setDefaultConnection('testing');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_all_bulk_mutations_pin_the_current_school_even_without_global_scopes(): void
    {
        foreach (['increment', 'decrement', 'incrementEach', 'decrementEach', 'touch', 'forceDelete'] as $method) {
            $queries = $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), function () use ($method): void {
                $builder = TenantCounter::withoutGlobalScopes();
                match ($method) {
                    'increment', 'decrement' => $builder->$method('counter', 1),
                    'incrementEach', 'decrementEach' => $builder->$method(['counter' => 1]),
                    'touch' => $builder->touch('updated_at'),
                    'forceDelete' => $builder->forceDelete(),
                };
            }));
            self::assertCount(1, $queries, $method);
            self::assertStringContainsString('"tenant_counters"."school_id" = ', $queries[0]['query'], $method);
            self::assertContains(self::SCHOOL_A, $queries[0]['bindings'], $method);
        }
    }

    public function test_counter_extras_cannot_move_rows_to_another_school(): void
    {
        foreach (['increment', 'decrement', 'incrementEach', 'decrementEach'] as $method) {
            try {
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), function () use ($method): void {
                    $builder = TenantCounter::query();
                    if (str_ends_with($method, 'Each')) {
                        $builder->$method(['counter' => 1], ['school_id' => self::SCHOOL_B]);
                    } else {
                        $builder->$method('counter', 1, ['school_id' => self::SCHOOL_B]);
                    }
                });
                self::fail($method.' accepted a foreign school');
            } catch (LogicException $exception) {
                self::assertSame('Доступ к другой школе запрещён.', $exception->getMessage());
            }
        }
    }

    public function test_related_force_delete_pins_the_current_school_for_direct_and_parent_relations(): void
    {
        foreach ([DirectRelatedCounter::class, ChildRelatedCounter::class] as $model) {
            $queries = $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A),
                fn () => $model::withoutGlobalScopes()->forceDelete()));
            self::assertCount(1, $queries);
            $table = $model === DirectRelatedCounter::class ? 'related_counters' : 'tenant_counters';
            self::assertStringContainsString('"'.$table.'"."school_id" = ', $queries[0]['query']);
            self::assertContains(self::SCHOOL_A, $queries[0]['bindings']);
            try {
                $this->tenant->runFor(TenantKey::platform(), fn () => $model::query()->forceDelete());
                self::fail('Related forceDelete accepted a platform context.');
            } catch (LogicException $exception) {
                self::assertSame('Related-school records require a school.', $exception->getMessage());
            }
        }
    }

    public function test_related_counter_extras_cannot_move_to_a_foreign_school_or_parent(): void
    {
        foreach ([DirectRelatedCounter::class, ChildRelatedCounter::class] as $model) {
            foreach (['increment', 'decrement', 'incrementEach', 'decrementEach'] as $method) {
                $denied = (object) ['value' => false];
                $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A),
                    function () use ($model, $method, $denied): void {
                        $builder = $model::query();
                        $extra = [$model === DirectRelatedCounter::class ? 'school_id' : 'parent_id' => self::SCHOOL_B];
                        try {
                            str_ends_with($method, 'Each') ? $builder->$method(['counter' => 1], $extra) : $builder->$method('counter', 1, $extra);
                        } catch (LogicException $exception) {
                            self::assertNotSame('', $exception->getMessage());
                            $denied->value = true;
                        }
                    }));
                self::assertTrue($denied->value, $model.'::'.$method.' accepted foreign relation extras');
            }
        }
    }

    public function test_related_counter_writes_preserve_own_school_extras_and_scope(): void
    {
        foreach (['increment', 'decrement', 'incrementEach', 'decrementEach'] as $method) {
            $queries = $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A),
                function () use ($method): void {
                    $builder = DirectRelatedCounter::query();
                    $extra = ['school_id' => self::SCHOOL_A];
                    str_ends_with($method, 'Each') ? $builder->$method(['counter' => 1], $extra) : $builder->$method('counter', 1, $extra);
                }));
            self::assertCount(1, $queries);
            self::assertStringContainsString('"related_counters"."school_id" = ', $queries[0]['query']);
            self::assertContains(self::SCHOOL_A, $queries[0]['bindings']);
        }
    }

    public function test_truncate_is_refused_for_direct_and_related_tenant_builders(): void
    {
        foreach ([TenantCounter::class, DirectRelatedCounter::class, ChildRelatedCounter::class] as $model) {
            try {
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $model::query()->truncate());
                self::fail('truncate was accepted for '.$model);
            } catch (LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_related_queries_cannot_outlive_the_school_that_applied_the_scope(): void
    {
        foreach ([DirectRelatedCounter::class, ChildRelatedCounter::class] as $model) {
            $builder = $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $model::query()->applyScopes());
            $sameSchool = $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => (clone $builder)->get()));
            self::assertCount(1, $sameSchool);
            try {
                $this->connection->pretend(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL_B), fn () => $builder->get()));
                self::fail('related query survived a tenant switch');
            } catch (LogicException $exception) {
                self::assertSame('Доступ к другой школе запрещён.', $exception->getMessage());
            }
        }
    }
}

final class TenantCounter extends Model
{
    use BelongsToTenant;

    protected $table = 'tenant_counters';

    public $timestamps = false;
}

final class DirectRelatedCounter extends Model implements RelatedTenantRecord
{
    use BelongsToRelatedTenant;

    protected $table = 'related_counters';

    public static function schoolRelation(): array
    {
        return ['school_id', null];
    }
}

final class ChildRelatedCounter extends Model implements RelatedTenantRecord
{
    use BelongsToRelatedTenant;

    protected $table = 'child_counters';

    public static function schoolRelation(): array
    {
        return ['parent_id', TenantCounter::class];
    }
}
