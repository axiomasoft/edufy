<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Messenger\Application\Bridge\BridgeInbox;
use Messenger\Domain\Enums\BridgeEventStatus;
use Messenger\Domain\Models\BridgeEvent;

require_once __DIR__.'/support.php';

describe('Messenger bridge inbox', function (): void {
    it('is idempotent on duplicate event_id', function (): void {
        $eventId = (string) Str::ulid();
        $inbox = app(BridgeInbox::class);

        $first = $inbox->ingest(
            eventId: $eventId,
            event: 'sockit.post.published',
            subjectPublicId: 'post-1',
            occurredAt: new DateTimeImmutable,
            scope: 'contour:class',
        );

        $second = $inbox->ingest(
            eventId: $eventId,
            event: 'sockit.post.published',
            subjectPublicId: 'post-1',
            occurredAt: new DateTimeImmutable,
            scope: 'contour:class',
        );

        expect(BridgeEvent::query()->count())->toBe(1)
            ->and($second->event_id)->toBe($first->event_id);
    });

    it('fail-closes unknown scopes as skipped', function (): void {
        $event = app(BridgeInbox::class)->ingest(
            eventId: (string) Str::ulid(),
            event: 'sockit.post.published',
            subjectPublicId: 'post-2',
            occurredAt: new DateTimeImmutable,
            scope: 'unknown:scope',
        );

        expect($event->status)->toBe(BridgeEventStatus::Skipped);
    });
});
