<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use LogicException;

/** Deletes inbox rows only after the replay window. A shorter window would make a late retry look new. */
final readonly class InboxRetention
{
    /** @param  Closure(string, list<mixed>): list<object>  $query */
    public function __construct(private Closure $query) {}

    public function purge(): int
    {
        if (! FencedConsumer::retentionCoversReplay()) {
            throw new LogicException('Окно inbox короче окна replay.');
        }

        return count(($this->query)(
            'DELETE FROM carrier_inbox WHERE processed_at < clock_timestamp() - make_interval(secs => ?) RETURNING id',
            [FencedConsumer::RETENTION_SECONDS],
        ));
    }
}
