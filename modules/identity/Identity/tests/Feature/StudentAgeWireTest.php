<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Wire\Server\WireKernel;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** C3.1: identity.student_age_reader.* served by the owner (age facts only; the birth date never leaves identity). */
final class StudentAgeWireTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-student-age-secret-value-32';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('identity.wire.credentials', [[
            'caller' => 'academy',
            'sha256' => hash('sha256', $this->secret),
            'operations' => ['identity.student_age_reader.is_minor', 'identity.student_age_reader.age_band', 'identity.student_age_reader.age_years'],
            'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_answers_minor_band_and_years_without_the_birth_date(): void
    {
        $minor = User::factory()->create(['birth_date' => now()->subYears(15)->toDateString()]);
        $adult = User::factory()->create(['birth_date' => now()->subYears(30)->toDateString()]);
        $unknown = User::factory()->create(['birth_date' => null]);

        $response = $this->wire('is-minor', 'is_minor', ['student_id' => $minor->id]);
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertTrue($response->json('data.result'));
        $this->assertStringNotContainsString((string) $minor->birth_date?->format('Y-m-d'), (string) $response->getContent());
        $this->assertFalse($this->wire('is-minor', 'is_minor', ['student_id' => $adult->id])->json('data.result'));
        $this->assertNull($this->wire('is-minor', 'is_minor', ['student_id' => $unknown->id])->json('data.result'));
        $this->assertSame('adult', $this->wire('age-band', 'age_band', ['user_id' => $adult->id])->json('data.result'));
        $this->assertSame(30, $this->wire('age-years', 'age_years', ['user_id' => $adult->id])->json('data.result'));
    }

    public function test_rejects_a_non_uuid_id(): void
    {
        $this->assertSame(422, $this->wire('is-minor', 'is_minor', ['student_id' => 'not-a-uuid'])->status());
    }

    /** @param array<string, mixed> $payload */
    private function wire(string $path, string $operation, array $payload): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/student-age-reader/'.$path, [
            'operation_id' => (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'student_age_reader.'.$operation],
            'reason' => null,
            'payload' => $payload,
        ]);
    }
}
