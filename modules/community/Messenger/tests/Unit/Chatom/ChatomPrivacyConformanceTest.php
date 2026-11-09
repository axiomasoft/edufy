<?php

declare(strict_types=1);

use Messenger\Application\ChatTranscript\QualifyChatomDriver;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

it('suppresses push notifications for held, rejected, hidden, tombstoned, or foreground-active recipients and never leaks message bodies', function (): void {
    $witness = new SyntheticP08ChatomWitnesses;
    $qualifier = new QualifyChatomDriver($witness);

    foreach (['held', 'rejected', 'hidden', 'tombstoned'] as $status) {
        $decision = $qualifier->checkPushPrivacy('ch-1', 'msg-1', 'student-1', $status, 'offline');
        expect($decision->allowed)->toBeFalse()
            ->and($decision->redacted)->toBeTrue()
            ->and($decision->metadata['push_dispatched'])->toBeFalse()
            ->and($decision->metadata['body_leaked'])->toBeFalse();
    }

    $foreground = $qualifier->checkPushPrivacy('ch-1', 'msg-1', 'student-1', 'published', 'active_foreground');
    expect($foreground->allowed)->toBeFalse()
        ->and($foreground->reason)->toBe('chatom.active_foreground_push_suppressed')
        ->and($foreground->metadata['push_dispatched'])->toBeFalse();

    $offlinePublished = $qualifier->checkPushPrivacy('ch-1', 'msg-1', 'student-1', 'published', 'offline');
    expect($offlinePublished->allowed)->toBeTrue()
        ->and($offlinePublished->redacted)->toBeTrue()
        ->and($offlinePublished->metadata['push_dispatched'])->toBeTrue()
        ->and($offlinePublished->metadata['body_leaked'])->toBeFalse();
});
