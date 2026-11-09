<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** identity.guardianship.read: {parent_id, student_id} links for a parent, for students, or both; ids only. */
final class GuardianshipWireTest extends TestCase
{
    use RefreshDatabase;
    use WireTestEnvelope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowCaller('school', ['identity.guardianship.read']);
    }

    public function test_reads_links_by_parent_by_students_and_by_both(): void
    {
        $parent = User::factory()->create(['name' => 'Hidden Parent']);
        $other = User::factory()->create();
        [$first, $second, $stranger] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $first->id]);
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $second->id]);
        ParentLink::factory()->create(['parent_id' => $other->id, 'student_id' => $second->id]);

        $byParent = $this->wire('identity.guardianship.read', ['parent_id' => $parent->id]);
        $this->assertSame(200, $byParent->status(), (string) $byParent->getContent());
        $this->assertStringNotContainsString('Hidden Parent', (string) $byParent->getContent());
        $this->assertEqualsCanonicalizing([
            ['parent_id' => $parent->id, 'student_id' => $first->id],
            ['parent_id' => $parent->id, 'student_id' => $second->id],
        ], $byParent->json('data.result.links'));

        $byStudents = $this->wire('identity.guardianship.read', ['parent_id' => null, 'student_ids' => [$second->id, $stranger->id]]);
        $this->assertEqualsCanonicalizing([
            ['parent_id' => $parent->id, 'student_id' => $second->id],
            ['parent_id' => $other->id, 'student_id' => $second->id],
        ], $byStudents->json('data.result.links'));

        $both = $this->wire('identity.guardianship.read', ['parent_id' => $parent->id, 'student_ids' => [$first->id, $stranger->id]]);
        $this->assertSame([['parent_id' => $parent->id, 'student_id' => $first->id]], $both->json('data.result.links'));

        $this->assertSame([], $this->wire('identity.guardianship.read', ['parent_id' => (string) Str::uuid7()])->json('data.result.links'));
    }

    public function test_requires_a_parent_or_students_and_uuids(): void
    {
        $this->assertSame(422, $this->wire('identity.guardianship.read', ['parent_id' => null, 'student_ids' => []])->status());
        $this->assertSame(422, $this->wire('identity.guardianship.read', ['parent_id' => 'not-a-uuid'])->status());
        $tooMany = array_map(static fn (): string => (string) Str::uuid7(), range(1, 201));
        $this->assertSame(422, $this->wire('identity.guardianship.read', ['student_ids' => $tooMany])->status());
    }

    public function test_rejects_a_caller_without_the_operation(): void
    {
        $this->allowCaller('school', ['identity.principal.resolve']);

        $this->assertSame(403, $this->wire('identity.guardianship.read', ['parent_id' => (string) Str::uuid7()])->status());
    }

    public function test_rejects_a_foreign_scope_owner(): void
    {
        $response = $this->withToken($this->secret)->postJson('/internal/v1/guardianship/read', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'guardianship.read'], 'reason' => null,
            'payload' => ['parent_id' => (string) Str::uuid7()],
        ]);

        $this->assertContains($response->status(), [403, 422]);
    }
}
