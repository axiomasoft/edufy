<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the six club domain tables with their database constraints', function (): void {
    foreach (['org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'org_clubs_kind_domain',
            'org_club_members_status_domain',
            'org_club_members_parent_approval_sync',
            'org_club_schedules_no_overlap',
            'org_club_sessions_status_domain',
            'org_club_attendance_status_domain',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(6);
});
