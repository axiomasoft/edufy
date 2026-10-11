<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Wire\Server\WireKernel;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** C1.2: identity.parent_relationship_reader.* served by the owner over its contract (ids only, read-only). */
final class ParentRelationshipWireTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-parent-links-secret-value-32';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('identity.wire.credentials', [[
            'caller' => 'school',
            'sha256' => hash('sha256', $this->secret),
            'operations' => [
                'identity.parent_relationship_reader.children_among',
                'identity.parent_relationship_reader.parents_for_students',
                'identity.parent_relationship_reader.student_ids_for_parent',
                'identity.parent_relationship_reader.links_parent_to_student',
            ],
            'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_answers_every_parent_link_read_and_nothing_about_strangers(): void
    {
        $parent = User::factory()->create(['name' => 'Hidden Parent']);
        $other = User::factory()->create();
        [$first, $second, $stranger] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $first->id]);
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $second->id]);
        ParentLink::factory()->create(['parent_id' => $other->id, 'student_id' => $second->id]);
        $unknown = (string) Str::uuid7();

        $among = $this->wire('children-among', 'children_among', ['parent_id' => $parent->id, 'student_ids' => [$first->id, $stranger->id, $unknown, $first->id]]);
        $this->assertSame(200, $among->status(), (string) $among->getContent());
        $this->assertSame([$first->id], $among->json('data.result'));
        $this->assertStringNotContainsString('Hidden Parent', (string) $among->getContent());

        $children = $this->wire('student-ids-for-parent', 'student_ids_for_parent', ['parent_id' => $parent->id]);
        $expected = [$first->id, $second->id];
        sort($expected);
        $this->assertSame($expected, $children->json('data.result'));
        $this->assertSame([], $this->wire('student-ids-for-parent', 'student_ids_for_parent', ['parent_id' => $unknown])->json('data.result'));

        $parents = $this->wire('parents-for-students', 'parents_for_students', ['student_ids' => [$second->id, $first->id, $stranger->id]])->json('data.result');
        $byStudent = [];
        foreach ($parents as $row) {
            $ids = $row['parent_ids'];
            sort($ids);
            $byStudent[$row['student_id']] = $ids;
        }
        $pair = [$parent->id, $other->id];
        sort($pair);
        $this->assertSame([$first->id => [$parent->id], $second->id => $pair], array_intersect_key($byStudent, [$first->id => 1, $second->id => 1]));
        $this->assertArrayNotHasKey($stranger->id, $byStudent);

        $this->assertTrue($this->wire('links-parent-to-student', 'links_parent_to_student', ['parent_id' => $parent->id, 'student_id' => $first->id])->json('data.result'));
        $this->assertFalse($this->wire('links-parent-to-student', 'links_parent_to_student', ['parent_id' => $parent->id, 'student_id' => $stranger->id])->json('data.result'));
    }

    public function test_rejects_a_non_uuid_id(): void
    {
        $this->assertSame(422, $this->wire('children-among', 'children_among', ['parent_id' => 'not-a-uuid', 'student_ids' => []])->status());
    }

    public function test_rejects_a_caller_without_the_operation(): void
    {
        config()->set('identity.wire.credentials', [[
            'caller' => 'school', 'sha256' => hash('sha256', $this->secret),
            'operations' => ['identity.parent_relationship_reader.children_among'], 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);

        $this->assertSame(403, $this->wire('student-ids-for-parent', 'student_ids_for_parent', ['parent_id' => (string) Str::uuid7()])->status());
    }

    /** @param array<string, mixed> $payload */
    private function wire(string $path, string $operation, array $payload): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/parent-relationship-reader/'.$path, [
            'operation_id' => (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'parent_relationship_reader.'.$operation],
            'reason' => null,
            'payload' => $payload,
        ]);
    }
}
