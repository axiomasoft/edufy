<?php
namespace Notifications\Application;
final readonly class P167RecipientProbe {
    public function __construct(private \Identity\Contracts\AccountReader $accounts, private \Journal\Contracts\NotificationAudienceReader $audience) {}
}
