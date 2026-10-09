<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Showcase\Domain\Models\EnrollmentRequest;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants D53 lifecycle registry', function (): void {
    it('covers every communications personal-data model with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [
            ChannelMeta::class,
            HeldMessage::class,
            ModerationRecord::class,
            BridgeEvent::class,
            PostMeta::class,
            Poll::class,
            PollVote::class,
            Report::class,
            Sanction::class,
            Appeal::class,
            EnrollmentRequest::class,
        ];
        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }
    });

    it('covers moderation carriers with a named retain basis', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        expect($registry->policyFor(model: Report::class)->mechanism())->toBe('retain');
    });

    it('registers messenger and social erasure contours with port-not-implemented reporting', function (): void {
        $report = app(MessengerErasureHandler::class)->erase(subjectUserId: User::factory()->create()->id);
        expect($report->counts['port_not_implemented'] ?? 0)->toBe(1)
            ->and($report->retentionBasis)->not->toBeNull();
    });
});
