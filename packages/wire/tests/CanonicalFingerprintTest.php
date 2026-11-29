<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Server\InputFingerprint;
use Edufy\Wire\Server\JsonCanonicalizer;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CanonicalFingerprintTest extends TestCase
{
    public static function vectors(): iterable
    {
        $vectors = json_decode(file_get_contents(__DIR__.'/Fixtures/jcs-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($vectors['appendix_b'] as $bits => $expected) {
            yield 'IEEE 754 '.$bits => [unpack('E', hex2bin((string) $bits))[1], $expected];
        }
        foreach ($vectors['json'] as $json => $expected) {
            yield 'JSON '.$json => [JsonCanonicalizer::parseStrict((string) $json), $expected];
        }
    }

    #[DataProvider('vectors')]
    public function test_canonical_bytes(mixed $value, ?string $expected): void
    {
        if ($expected === null) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame($expected, JsonCanonicalizer::canonicalize($value));
    }

    public function test_duplicate_keys_have_decoded_json_pointers(): void
    {
        $vectors = json_decode(file_get_contents(__DIR__.'/Fixtures/jcs-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($vectors['duplicates'] as $json => $expected) {
            try {
                JsonCanonicalizer::parseStrict($json, $pointer);
                self::fail('Accepted a duplicate object key.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Duplicate JSON object key.', $e->getMessage());
                self::assertSame($expected, $pointer);
            }
        }
    }

    public function test_syntax_encoding_and_numeric_overflow_are_rejected(): void
    {
        foreach (['[1,]', '"\ud800"', "\"\xff\"", '{"overflow":1e999}'] as $json) {
            try {
                JsonCanonicalizer::parseStrict($json);
                self::fail('Accepted invalid JSON input.');
            } catch (JsonException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        foreach ([-INF, NAN, ['a' => 1], "\xff"] as $value) {
            try {
                JsonCanonicalizer::canonicalize($value);
                self::fail('Accepted a non-JCS value.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_shortest_float_is_independent_of_application_precision(): void
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            self::assertSame('333333333.3333333', JsonCanonicalizer::canonicalize(333333333.33333329));
            self::assertSame('3', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function test_permanent_dual_read_and_actor_binding(): void
    {
        $fingerprint = static fn (string $json) => InputFingerprint::forWireEnvelope('test', JsonCanonicalizer::parseStrict($json),
            json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $object = $fingerprint('{"scope":{},"payload":{}}');
        $list = $fingerprint('{"scope":{},"payload":[]}');
        $different = $fingerprint('{"scope":{},"payload":[1]}');

        $legacy = hash('sha256', '{"expected_revision":null,"operation":"test","payload":[],"scope":[]}');
        $jcs = 'jcs-sha256-v1:'.hash('sha256', '{"expected_revision":null,"operation":"test","payload":{},"scope":{}}');
        self::assertSame($legacy, $object->forStorage(false));
        self::assertSame($jcs, $object->forStorage());
        self::assertTrue($object->matchesStored($legacy));
        self::assertTrue($object->matchesStored($jcs));
        self::assertTrue($list->matchesStored($legacy));
        self::assertFalse($list->matchesStored($jcs));
        self::assertFalse($different->matchesStored($legacy));
        self::assertFalse($different->matchesStored($jcs));
        self::assertFalse($object->matchesStored('jcs-sha256-v2:'.$legacy));

        $actor = $object->forActor('alice');
        self::assertSame(hash('sha256', "alice\0".$legacy), $actor->forStorage(false));
        self::assertSame('jcs-sha256-v1:'.hash('sha256', "alice\0".$jcs), $actor->forStorage());
        foreach ([$actor->forStorage(false), $actor->forStorage()] as $stored) {
            self::assertTrue($actor->matchesStored($stored));
            self::assertFalse($different->forActor('alice')->matchesStored($stored));
            self::assertFalse($object->forActor('bob')->matchesStored($stored));
        }
    }
}
