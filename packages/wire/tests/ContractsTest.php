<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\ErrorCode;

/** Every owner contract compiles, every example validates against its owner schema, errors.json == ErrorCode. */
final class ContractsTest extends WireTestCase
{
    public function test_every_operation_example_validates_against_the_owner_schema(): void
    {
        $catalog = self::catalog();
        $count = 0;
        foreach ($catalog->owners() as $owner) {
            foreach ($catalog->operations($owner) as $op) {
                $req = $op->examples['request'];
                $res = $op->examples['response'];
                self::assertSame([], $catalog->validator()->validate($req, $op->requestSchemaId), $op->id.' request example');
                self::assertSame([], $catalog->validator()->validate($res, $op->responseSchemaId), $op->id.' response example');
                self::assertMatchesRegularExpression('#^/internal/v1/[a-z0-9-]+/[a-z0-9-]+$#', $op->path);
                $count++;
            }
        }
        self::assertGreaterThan(200, $count);
    }

    public function test_request_schema_rejects_unknown_envelope_fields_and_bad_payload(): void
    {
        $catalog = self::catalog();
        $op = $catalog->operation('government.territories.read');
        $good = json_decode((string) json_encode($op->examples['request']), true);
        $bad = $good + ['caller_service' => 'school'];
        self::assertNotSame([], $catalog->validator()->validate(json_decode((string) json_encode($bad), false), $op->requestSchemaId));
        $bad = $good;
        unset($bad['payload']['country_code']);
        $violations = $catalog->validator()->validate(json_decode((string) json_encode($bad), false), $op->requestSchemaId);
        self::assertNotSame([], $violations);
        self::assertStringNotContainsString('example', (string) json_encode($violations), 'violations carry pointers/keywords only');
    }

    public function test_errors_catalogue_matches_error_codes(): void
    {
        $doc = json_decode((string) file_get_contents(self::contractsDir().'/_shared/errors.json'), true);
        $codes = [];
        foreach ($doc['errors'] as $e) {
            $code = ErrorCode::from($e['code']);
            self::assertSame($code->http(), $e['http'], $e['code']);
            self::assertSame($code->retryable(), $e['retryable'], $e['code']);
            self::assertSame($code->defaultOutcome()->value, $e['outcome'], $e['code']);
            $codes[] = $e['code'];
        }
        self::assertEqualsCanonicalizing(array_map(static fn (ErrorCode $c): string => $c->value, ErrorCode::cases()), $codes);
    }

    public function test_event_examples_validate(): void
    {
        $v = new SchemaValidator(self::contractsDir());
        $files = glob(self::contractsDir().'/*/events/*/v*.schema.json') ?: [];
        self::assertGreaterThan(40, count($files));
        foreach ($files as $file) {
            $schema = json_decode((string) file_get_contents($file), false);
            foreach ($schema->examples as $example) {
                self::assertSame([], $v->validate($example, $schema->{'$id'}), $file);
            }
            $broken = clone $schema->examples[0];
            $broken->producer = 'someone_else';
            self::assertNotSame([], $v->validate($broken, $schema->{'$id'}), $file.' producer is pinned');
        }
    }
}
