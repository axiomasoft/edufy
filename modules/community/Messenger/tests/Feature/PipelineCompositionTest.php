<?php

declare(strict_types=1);

use Chatom\Facades\Chatom;
use Chatom\Pipeline\Pipes\ApplyContentFilters;
use Chatom\Pipeline\Pipes\AttachExtensions;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Pipeline\Pipes\BroadcastMessage;
use Chatom\Pipeline\Pipes\EnforceRateLimit;
use Chatom\Pipeline\Pipes\NormalizeContent;
use Chatom\Pipeline\Pipes\NotifyOfflineMembers;
use Chatom\Pipeline\Pipes\ParseMentions;
use Chatom\Pipeline\Pipes\PersistAttachments;
use Chatom\Pipeline\Pipes\PersistMentions;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Pipeline\Pipes\TriggerWebhooks;
use Chatom\Pipeline\Pipes\ValidateAttachments;
use Chatom\Pipeline\Pipes\ValidateContent;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Chatom\Pipes\PrescreenGatePipe;
use Messenger\Infrastructure\Chatom\Pipes\RecordModerationPipe;

describe('Chatom school_messenger pipeline composition', function (): void {
    it('declares sixteen stages with host insertion points', function (): void {
        $panel = Chatom::panel(name: ChatomMessengerDriver::PANEL);
        $pipes = $panel->pipelineOverride();

        expect($pipes)->toHaveCount(16)
            ->and($pipes[7])->toBe(PrescreenGatePipe::class)
            ->and($pipes[8])->toBe(PersistMessage::class)
            ->and($pipes[12])->toBe(RecordModerationPipe::class)
            ->and($pipes)->toBe([
                ValidateContent::class,
                NormalizeContent::class,
                ParseMentions::class,
                AuthorizeSender::class,
                ValidateAttachments::class,
                ApplyContentFilters::class,
                EnforceRateLimit::class,
                PrescreenGatePipe::class,
                PersistMessage::class,
                PersistMentions::class,
                PersistAttachments::class,
                AttachExtensions::class,
                RecordModerationPipe::class,
                BroadcastMessage::class,
                TriggerWebhooks::class,
                NotifyOfflineMembers::class,
            ]);
    });
});
