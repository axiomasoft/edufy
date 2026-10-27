<?php

declare(strict_types=1);

namespace Notifications\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Notifications\Application\Categories\EmitterOwnership;
use Notifications\Application\Delivery\ExternalIntentMachine;

/** Owner handlers for notifications.intents.submit and notifications.intents.status. */
final readonly class IntentHandlers
{
    public function __construct(private ExternalIntentMachine $intents, private EmitterOwnership $ownership) {}

    public function submit(OperationRequest $request): HandlerResult
    {
        $this->ownership->assertIntent($request);

        return new HandlerResult(['result' => ['intent_id' => $this->intents->submit($request)]], 'pending');
    }

    public function status(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->intents->status($request)]);
    }
}
