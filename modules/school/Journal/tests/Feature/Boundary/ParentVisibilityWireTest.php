<?php

declare(strict_types=1);

use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Journal\Contracts\ParentVisibility;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

/**
 * Producer boundary: school.parent_visibility.check over the real HTTP kernel. The decision itself is
 * ParentVisibilityPolicy (Journal marks/behavior tests); here: wire mapping, school scope and fail-closed defaults.
 */
const PARENT_VISIBILITY_BEARER = 'school-parent-visibility-bearer-0001';

const PARENT_VISIBILITY_OTHER_BEARER = 'school-parent-visibility-other-0001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'notifications', 'sha256' => hash('sha256', PARENT_VISIBILITY_BEARER), 'testing' => true,
        'operations' => ['school.parent_visibility.check']],
        ['caller' => 'community', 'sha256' => hash('sha256', PARENT_VISIBILITY_OTHER_BEARER), 'testing' => true, 'operations' => ['school.enrollment.verify']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $this->calls = [];
    $calls = &$this->calls;
    app()->instance(ParentVisibility::class, new class($calls) implements ParentVisibility
    {
        /** @param list<array{string, list<string>, string, string}> $calls */
        public function __construct(private array &$calls) {}

        public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
        {
            $this->calls[] = ['marks', $markIds, $parentId, $at->format(DATE_ATOM)];

            return [$markIds[0] => true];
        }

        public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
        {
            $this->calls[] = ['behavior', $noteIds, $parentId, $at->format(DATE_ATOM)];

            return array_fill_keys($noteIds, false);
        }
    });
});

it('returns the same per-id decisions as the local marks and behavior contracts for the same ids and time', function (): void {
    $school = School::factory()->create()->id;
    [$first, $second, $parent] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $at = '2026-10-12T08:00:00+00:00';
    $owner = app(ParentVisibility::class);
    $marks = $owner->marks([$first, $second], $parent, new DateTimeImmutable($at));
    $behavior = $owner->behavior([$first], $parent, new DateTimeImmutable($at));
    $this->calls = [];

    $response = visibilityCheckWire(['parent_id' => $parent, 'at' => $at, 'items' => [
        ['kind' => 'mark', 'id' => $first], ['kind' => 'mark', 'id' => $second],
        ['kind' => 'mark', 'id' => $first], ['kind' => 'behavior', 'id' => $first],
    ]], $school);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result.items'))->toBe([
            ['kind' => 'mark', 'id' => $first, 'visible' => ($marks[$first] ?? false) === true],
            ['kind' => 'mark', 'id' => $second, 'visible' => ($marks[$second] ?? false) === true],
            ['kind' => 'behavior', 'id' => $first, 'visible' => ($behavior[$first] ?? false) === true],
        ])
        ->and($this->calls)->toBe([['marks', [$first, $second], $parent, $at], ['behavior', [$first], $parent, $at]]);
});

it('answers only in a school scope and rejects malformed ids', function (): void {
    $school = School::factory()->create()->id;
    $valid = ['parent_id' => (string) Str::uuid7(), 'at' => '2026-10-12T08:00:00+00:00',
        'items' => [['kind' => 'mark', 'id' => (string) Str::uuid7()]]];

    expect(visibilityCheckWire($valid, null)->status())->toBe(403)
        ->and(visibilityCheckWire(['items' => [['kind' => 'mark', 'id' => 'not-a-uuid']]] + $valid, $school)->status())->toBe(422)
        ->and($this->calls)->toBe([]);
});

/** @param array<string, mixed> $payload */
function visibilityCheckWire(array $payload, ?string $school, ?string $bearer = PARENT_VISIBILITY_BEARER): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/parent-visibility/check', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'parent_visibility.check'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('checks marks and behavior notes in one batch in request order with the owner decision per kind', function (): void {
    $school = School::factory()->create()->id;
    [$mark, $second, $note, $parent] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $at = '2026-10-12T08:00:00+00:00';

    $response = visibilityCheckWire(['parent_id' => $parent, 'at' => $at, 'items' => [
        ['kind' => 'behavior', 'id' => $note], ['kind' => 'mark', 'id' => $mark], ['kind' => 'mark', 'id' => $second], ['kind' => 'mark', 'id' => $mark],
    ]], $school);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result.items'))->toBe([
            ['kind' => 'behavior', 'id' => $note, 'visible' => false],
            ['kind' => 'mark', 'id' => $mark, 'visible' => true],
            ['kind' => 'mark', 'id' => $second, 'visible' => false],
        ])
        ->and($this->calls)->toBe([['marks', [$mark, $second], $parent, $at], ['behavior', [$note], $parent, $at]]);
});

it('checks only in a school scope, rejects malformed batches and enforces the bearer and operation grant', function (): void {
    $school = School::factory()->create()->id;
    $item = ['kind' => 'mark', 'id' => (string) Str::uuid7()];
    $valid = ['parent_id' => (string) Str::uuid7(), 'at' => '2026-10-12T08:00:00+00:00', 'items' => [$item]];

    expect(visibilityCheckWire($valid, null)->status())->toBe(403)
        ->and(visibilityCheckWire(['items' => []] + $valid, $school)->status())->toBe(422)
        ->and(visibilityCheckWire(['items' => array_fill(0, 201, $item)] + $valid, $school)->status())->toBe(422)
        ->and(visibilityCheckWire(['items' => [['kind' => 'note', 'id' => $item['id']]]] + $valid, $school)->status())->toBe(422)
        ->and(visibilityCheckWire(['items' => [['kind' => 'mark', 'id' => 'x']]] + $valid, $school)->status())->toBe(422)
        ->and(visibilityCheckWire($valid, $school, bearer: null)->status())->toBe(401)
        ->and(visibilityCheckWire($valid, $school, bearer: PARENT_VISIBILITY_OTHER_BEARER)->status())->toBe(403)
        ->and($this->calls)->toBe([]);
});
