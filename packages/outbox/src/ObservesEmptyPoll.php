<?php

declare(strict_types=1);

namespace Edufy\Outbox;

interface ObservesEmptyPoll
{
    public function afterEmptyPoll(): void;
}
