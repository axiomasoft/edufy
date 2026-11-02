<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Transcript;

interface ChannelAuthorization
{
    public function local(string $channel, string $account, string $assistant, string $purpose): int;
}
