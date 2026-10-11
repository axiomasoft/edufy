<?php

declare(strict_types=1);

namespace Platform\Tests\Support;

use Illuminate\Support\Facades\DB;

/** Platform migrations call identity.assert_canonical_reference_v1. The identity schema is not in this app. */
final class CanonicalReferenceStub
{
    public static function install(): void
    {
        DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
    }
}
