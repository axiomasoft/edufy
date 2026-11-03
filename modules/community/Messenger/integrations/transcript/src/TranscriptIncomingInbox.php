<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;

/** The real business intake consumer: native route -> current host composition -> owning durable ACK. */
final readonly class TranscriptIncomingInbox implements IncomingInbox
{
    public function __construct(private TranscriptTextFactory $factory) {}

    public function accept(IncomingInput $input): InboxAcceptance
    {
        return $this->factory->input($input)->inbox->accept($input);
    }
}
