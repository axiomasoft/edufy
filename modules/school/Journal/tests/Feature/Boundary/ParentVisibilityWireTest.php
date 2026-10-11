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
 * C1.2 producer boundary: school.parent_visibility.* over the real HTTP kernel. The decision itself is
 * ParentVisibilityPolicy (Journal marks/behavior tests); here: wire mapping, school scope and fail-closed defaults.
 */
const PARENT_VISIBILITY_BEARER = 'school-parent-visibility-bearer-0001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'notifications', 'sha256' => hash('sha256', PARENT_VISIBILITY_BEARER), 'testing' => true,
        'operations' => ['school.parent_visibility.marks', 'school.parent_visibility.behavior']]]);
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

/** @param array<string, mixed> $payload */
function visibilityWire(string $op, array $payload, ?string $school): TestResponse
{
    return test()->withToken(PARENT_VISIBILITY_BEARER)->postJson('/internal/v1/parent-visibility/'.$op, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'parent_visibility.'.$op],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('answers each id with the owner decision and false for anything it did not confirm', function (): void {
    $school = School::factory()->create()->id;
    [$first, $second, $parent] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

    $marks = visibilityWire('marks', ['mark_ids' => [$first, $second, $first], 'parent_id' => $parent, 'at' => '2026-10-12T08:00:00+00:00'], $school);
    expect($marks->status())->toBe(200, (string) $marks->getContent())
        ->and($marks->json('data.result'))->toBe([['id' => $first, 'visible' => true], ['id' => $second, 'visible' => false]])
        ->and($this->calls[0])->toBe(['marks', [$first, $second], $parent, '2026-10-12T08:00:00+00:00']);

    $behavior = visibilityWire('behavior', ['note_ids' => [$first], 'parent_id' => $parent, 'at' => '2026-10-12T08:00:00+00:00'], $school);
    expect($behavior->json('data.result'))->toBe([['id' => $first, 'visible' => false]]);

    expect(visibilityWire('marks', ['mark_ids' => [], 'parent_id' => $parent, 'at' => '2026-10-12T08:00:00+00:00'], $school)->json('data.result'))->toBe([])
        ->and($this->calls)->toHaveCount(2);
});

it('answers only in a school scope and rejects malformed ids', function (): void {
    $school = School::factory()->create()->id;
    $parent = (string) Str::uuid7();

    expect(visibilityWire('marks', ['mark_ids' => [(string) Str::uuid7()], 'parent_id' => $parent, 'at' => '2026-10-12T08:00:00+00:00'], null)->status())->toBe(403)
        ->and(visibilityWire('marks', ['mark_ids' => ['not-a-uuid'], 'parent_id' => $parent, 'at' => '2026-10-12T08:00:00+00:00'], $school)->status())->toBe(422)
        ->and($this->calls)->toBe([]);
});
