<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C1.1: a canonical Identity account in school module tests. Only the account id crosses the boundary (K1); Identity is
 * not part of the school app, so nothing is stored here and the accepting stub stands in for
 * identity.assert_canonical_reference_v1 (the school triggers call it). Attributes such as is_platform_admin are kept
 * for the scripted Identity ports of a test. It is a transient model so the fixture helpers keep their Model keys.
 *
 * @property string $id
 */
final class CanonicalAccount extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public static function factory(): self
    {
        return new self;
    }

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes = []): self
    {
        self::acceptCanonicalReferences();
        $account = new self;
        $account->forceFill($attributes + ['id' => (string) Str::uuid7()]);

        return $account;
    }

    /** Declares an account the Identity owner does not know: K1 raises 23503 for it, as the owner function does. */
    public static function absent(string $id): string
    {
        self::acceptCanonicalReferences();
        // Transaction-local (the test transaction): no table outside the service schema is created for the double.
        DB::select("SELECT set_config('edufy.k1_absent', coalesce(current_setting('edufy.k1_absent', true), '') || ',' || ?, true)", [$id]);

        return $id;
    }

    /**
     * K1 owner double of identity.assert_canonical_reference_v1: references are canonical unless the test declared
     * the account absent (factories reference generated account ids). Idempotent inside the test transaction.
     */
    public static function acceptCanonicalReferences(): void
    {
        DB::unprepared(<<<'SQL'
CREATE SCHEMA IF NOT EXISTS identity;
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF position(',' || account_id::text IN coalesce(current_setting('edufy.k1_absent', true), '')) > 0 THEN
        RAISE EXCEPTION 'canonical account % is absent', account_id USING ERRCODE = '23503';
    END IF;
END $$;
SQL);
    }
}
