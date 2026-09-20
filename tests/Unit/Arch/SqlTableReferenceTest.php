<?php

declare(strict_types=1);

use Tests\Arch\Rules\SqlTableReference;

it('normalizes SQL table aliases', function (): void {
    expect(SqlTableReference::normalize('ai_tasks as task'))->toBe('ai_tasks')
        ->and(SqlTableReference::normalize('org_club_schedules as left_row'))->toBe('org_club_schedules')
        ->and(SqlTableReference::normalize('users'))->toBe('users');
});

it('recognizes system catalog relations', function (): void {
    expect(SqlTableReference::isSystemRelation('pg_class'))->toBeTrue()
        ->and(SqlTableReference::isSystemRelation('pg_catalog.pg_class'))->toBeTrue()
        ->and(SqlTableReference::isSystemRelation('information_schema.columns'))->toBeTrue()
        ->and(SqlTableReference::isSystemRelation('org_clubs'))->toBeFalse();
});
