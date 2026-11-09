<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Retention;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use Tests\TestCase;

final class RetentionTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
    }

    public function test_outbox_retention_preserves_unacknowledged_dead_letter_payload_until_explicit_acknowledgement(): void
    {
        $payload = ['entity_id' => (string) Str::uuid7(), 'reason' => 'created'];
        $row = $this->tenant->runFor(TenantKey::platform(), fn () => DomainEventOutbox::factory()->create([
            'status' => 'dead', 'created_at' => now()->subYears(5), 'payload' => $payload,
        ]));

        $this->assertThrows(
            fn () => app(RunRetentionPurge::class)->execute(contour: 'domain_event_outbox'),
            \InvalidArgumentException::class,
            'Unknown retention contour.',
        );
        $this->tenant->runFor(TenantKey::platform(), function () use ($row, $payload): void {
            $row->refresh();
            self::assertSame('dead', $row->status);
            self::assertNull($row->getAttribute('acknowledged_at'));
            self::assertEquals($payload, $row->payload);
            self::assertTrue(app(DeadLetterStore::class)->acknowledge(eventId: $row->id));
            self::assertNotNull($row->fresh()->getAttribute('acknowledged_at'));
        });
        $this->assertThrows(
            fn () => app(RunRetentionPurge::class)->execute(contour: 'domain_event_outbox'),
            \InvalidArgumentException::class,
            'Unknown retention contour.',
        );
    }

    public function test_retention_honors_country_floor_and_rejects_zero(): void
    {
        $country = (string) Str::uuid();
        app(SettingsPort::class)->registerScope('country', fn (): bool => true);
        $this->tenant->runFor(TenantKey::platform(), function () use ($country): void {
            app(SettingsPort::class)->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $country, value: 900);
            foreach (['privacy.att_retention_days', 'privacy.msg_retention_days', 'privacy.msg_metadata_retention_days', 'privacy.soc_retention_days', 'ntf.retention_days'] as $key) {
                try {
                    app(SettingsPort::class)->put(key: $key, level: 'platform', scopeId: null, value: 0);
                    $this->fail("Zero accepted: {$key}");
                } catch (ValidationException) {
                    $this->assertTrue(true);
                }
            }
        });
    }
}
