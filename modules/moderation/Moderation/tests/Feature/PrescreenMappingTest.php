<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Prescreen\VerdictMapper;
use Moderation\Tests\Support\ModerationTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** C5.1: legacy mapping assertions kept; the commerce entitlement is a scripted owner double (disabled). */
final class PrescreenMappingTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function syncMappings(): array
    {
        return [
            'allow publishes' => [['verdict' => 'allow'], 'published'],
            'allow with content_out redacts' => [['verdict' => 'allow', 'content_out' => 'clean'], 'published'],
            'hold queues' => [['verdict' => 'hold', 'case_id' => 'case-1'], 'held'],
            'reject blocks' => [['verdict' => 'reject', 'reasons' => ['Policy violation']], 'rejected'],
            'unknown fails closed to hold' => [['verdict' => 'maybe'], 'held'],
        ];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('syncMappings')]
    public function test_sync_verdict_mapping(array $response, string $expectedState): void
    {
        $mapped = app(VerdictMapper::class)->mapSync(response: $response, originalBody: 'original text');
        self::assertSame($expectedState, $mapped['state']);
        if ($expectedState === 'published' && isset($response['content_out'])) {
            self::assertSame('clean', $mapped['published_body'] ?? null);
            self::assertArrayNotHasKey('original_body', $mapped);
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function resolutionMappings(): array
    {
        return [
            'resolution allow publishes' => [['verdict' => 'allow'], 'published'],
            'resolution reject blocks' => [['verdict' => 'reject', 'reasons' => ['Manual reject']], 'rejected'],
        ];
    }

    /** @param array<string, mixed> $resolution */
    #[DataProvider('resolutionMappings')]
    public function test_async_resolution_mapping(array $resolution, string $expectedState): void
    {
        $mapped = app(VerdictMapper::class)->mapResolution(resolution: $resolution, originalBody: 'held body');
        self::assertSame($expectedState, $mapped['state']);
    }

    public function test_reject_without_reasons_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(VerdictMapper::class)->mapSync(response: ['verdict' => 'reject'], originalBody: 'x');
    }

    public function test_fail_closed_ritual_removing_hold_on_unknown_would_publish(): void
    {
        $mapper = app(VerdictMapper::class);
        self::assertSame('held', $mapper->mapSync(response: ['verdict' => '???'], originalBody: 'x')['state']);
    }

    /** @return array<string, array{0: string}> */
    public static function canonicalAgeBands(): array
    {
        return [
            'child' => ['child'],
            'teen' => ['teen'],
            'adult' => ['adult'],
            'unknown' => ['unknown'],
        ];
    }

    #[DataProvider('canonicalAgeBands')]
    public function test_canonical_age_band_is_accepted_before_entitlement(string $ageBand): void
    {
        try {
            app(PrescreenAdapter::class)->screen(request: [
                'body' => 'hello',
                'school_id' => 'not-a-uuid',
                'age_band' => $ageBand,
            ]);
            self::fail('Expected ValidationException for school_id.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('school_id', $exception->errors());
            self::assertArrayNotHasKey('age_band', $exception->errors());
        }
    }

    public function test_non_canonical_age_band_is_rejected(): void
    {
        try {
            app(PrescreenAdapter::class)->screen(request: [
                'body' => 'hello',
                'school_id' => '01934567-89ab-7def-8123-456789abcde0',
                'age_band' => '13_plus',
            ]);
            self::fail('Expected ValidationException for age_band.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('age_band', $exception->errors());
        }
    }
}
