<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\ErrorCode;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Every owner contract compiles, every example validates against its owner schema, errors.json == ErrorCode. */
final class ContractsTest extends WireTestCase
{
    public function test_every_operation_example_validates_against_the_owner_schema(): void
    {
        $catalog = self::catalog();
        $actual = [];
        foreach ($catalog->owners() as $owner) {
            foreach ($catalog->operations($owner) as $op) {
                $req = $op->examples['request'];
                $res = $op->examples['response'];
                self::assertSame([], $catalog->validator()->validate($req, $op->requestSchemaId), $op->id.' request example');
                self::assertSame([], $catalog->validator()->validate($res, $op->responseSchemaId), $op->id.' response example');
                self::assertMatchesRegularExpression('#^/internal/v1/[a-z0-9-]+/[a-z0-9-]+$#', $op->path);
                self::assertSame('contract:'.$op->id, $op->implementedIn);
                $actual[] = $op->id;
            }
        }
        // Owner service declarations are independent of the catalog being checked.
        $expected = [];
        foreach (glob(dirname(__DIR__, 3).'/apps/*/service.json') as $file) {
            $service = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            array_push($expected, ...$service['provides']['http']);
        }
        sort($expected);
        sort($actual);
        self::assertNotEmpty($expected);
        self::assertSame(count($expected), count(array_unique($expected)), 'owner declarations must be unique');
        self::assertSame(count($actual), count(array_unique($actual)), 'catalog operation identities must be unique');
        self::assertSame($expected, $actual, 'catalog operations must exactly match independent owner declarations');
    }

    public function test_catalog_reads_legacy_metadata_without_changing_operation_values(): void
    {
        $dir = $this->runDir('operation-metadata');
        $legacySchedule = 'C2.1';
        try {
            foreach (['current', 'legacy'] as $variant) {
                mkdir($dir.'/'.$variant.'/_shared', 0777, true);
            }
            foreach (self::catalog()->owners() as $owner) {
                $doc = json_decode((string) file_get_contents(self::contractsDir().'/'.$owner.'/http/v1/operations.json'), false, 512, JSON_THROW_ON_ERROR);
                foreach (['current', 'legacy'] as $variant) {
                    $path = $dir.'/'.$variant.'/'.$owner.'/http/v1';
                    mkdir($path, 0777, true);
                    if ($variant === 'legacy') {
                        foreach ($doc->operations as $operation) {
                            $operation->implemented_in = $legacySchedule;
                        }
                    }
                    file_put_contents($path.'/operations.json', json_encode($doc, JSON_THROW_ON_ERROR));
                }
            }

            $current = new ContractCatalog($dir.'/current');
            $legacy = new ContractCatalog($dir.'/legacy');
            self::assertSame($current->owners(), $legacy->owners());
            foreach ($current->owners() as $owner) {
                self::assertSame(array_keys($current->operations($owner)), array_keys($legacy->operations($owner)));
                foreach ($current->operations($owner) as $id => $operation) {
                    $old = $legacy->operation($id);
                    self::assertSame('contract:'.$id, $operation->implementedIn);
                    self::assertSame($legacySchedule, $old->implementedIn);
                    $values = get_object_vars($operation);
                    $oldValues = get_object_vars($old);
                    unset($values['implementedIn'], $oldValues['implementedIn']);
                    self::assertSame(serialize($values), serialize($oldValues), $id.' preserves every other typed value and example');
                }
            }
        } finally {
            if (is_dir($dir)) {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($dir);
            }
        }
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

    public function test_command_in_progress_envelope_validates(): void
    {
        $error = (object) ['code' => 'conflict', 'operation_id' => self::uuid(1), 'correlation_id' => self::uuid(2),
            'retryable' => true, 'outcome' => 'unknown', 'details' => [['reason' => 'command_in_progress']]];
        self::assertSame([], self::catalog()->validator()->validate($error, SchemaValidator::BASE.'_shared/error.schema.json'));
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
