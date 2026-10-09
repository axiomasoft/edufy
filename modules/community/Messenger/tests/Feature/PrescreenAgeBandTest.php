<?php

declare(strict_types=1);

use Chatom\Data\Messages\SendMessageData;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Messenger\Application\Holding\HoldingQueue;
use Messenger\Application\Ports\Identity\AgeBand;
use Messenger\Application\Ports\Identity\StudentAgeReader;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Infrastructure\Chatom\HostChatomAttachmentMapper;
use Messenger\Infrastructure\Chatom\Pipes\PrescreenGatePipe;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Moderation\Application\Prescreen\PrescreenAdapter;

require_once __DIR__.'/support.php';

describe('Prescreen age_band contract', function (): void {
    it('resolves child teen adult and unknown from identity birth dates', function (): void {
        $child = User::factory()->create(['birth_date' => now()->subYears(10)->toDateString()]);
        $teen = User::factory()->create(['birth_date' => now()->subYears(15)->toDateString()]);
        $adult = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $unknown = User::factory()->create(['birth_date' => null]);
        $reader = app(StudentAgeReader::class);

        expect($reader->ageBand(userId: $child->id))->toBe(AgeBand::Child)
            ->and($reader->ageBand(userId: $teen->id))->toBe(AgeBand::Teen)
            ->and($reader->ageBand(userId: $adult->id))->toBe(AgeBand::Adult)
            ->and($reader->ageBand(userId: $unknown->id))->toBe(AgeBand::Unknown)
            ->and($reader->ageBand(userId: $unknown->id)->isMinor())->toBeTrue()
            ->and($reader->isMinor(studentId: $unknown->id))->toBeNull();
    });

    it('rejects non-canonical age_band values including 13_plus', function (): void {
        expect(fn () => app(PrescreenAdapter::class)->screen(request: [
            'body' => 'hello',
            'school_id' => (string) Str::uuid7(),
            'age_band' => '13_plus',
            'surface' => 'messenger',
        ]))->toThrow(ValidationException::class);

        expect(fn () => app(PrescreenAdapter::class)->screen(request: [
            'body' => 'hello',
            'school_id' => (string) Str::uuid7(),
            'age_band' => '',
            'surface' => 'messenger',
        ]))->toThrow(ValidationException::class);
    });

    it('passes the identity age_band into PrescreenGate and uses unknown when resolution fails', function (): void {
        $child = User::factory()->create(['birth_date' => now()->subYears(10)->toDateString()]);
        $seen = [];
        $prescreen = new class($seen) implements PrescreenGate
        {
            /** @param list<string> $seen */
            public function __construct(private array &$seen) {}

            public function screen(array $request): array
            {
                $this->seen[] = is_string($request['age_band'] ?? null) ? $request['age_band'] : '';

                return ['state' => 'published'];
            }

            public function resolveHeld(array $resolution): array
            {
                return ['state' => 'published'];
            }
        };

        messengerRunPlatform(function () use ($prescreen, $child, &$seen): void {
            $pipe = new PrescreenGatePipe(
                prescreen: $prescreen,
                holdingQueue: app(HoldingQueue::class),
                channelMeta: app(ChannelMetaStoreRepository::class),
                studentAge: app(StudentAgeReader::class),
                attachmentMapper: app(HostChatomAttachmentMapper::class),
            );
            $pipe->handle(
                data: new SendMessageData(channelId: (string) Str::uuid7(), sender: $child, body: 'hi'),
                next: fn ($data) => $data,
            );

            $faultyAge = Mockery::mock(StudentAgeReader::class);
            $faultyAge->shouldReceive('ageBand')->andThrow(new RuntimeException('age lookup failed'));
            $faultPipe = new PrescreenGatePipe(
                prescreen: $prescreen,
                holdingQueue: app(HoldingQueue::class),
                channelMeta: app(ChannelMetaStoreRepository::class),
                studentAge: $faultyAge,
                attachmentMapper: app(HostChatomAttachmentMapper::class),
            );
            $faultPipe->handle(
                data: new SendMessageData(channelId: (string) Str::uuid7(), sender: $child, body: 'hi'),
                next: fn ($data) => $data,
            );
        });

        expect($seen)->toBe(['child', 'unknown']);
    });
});
