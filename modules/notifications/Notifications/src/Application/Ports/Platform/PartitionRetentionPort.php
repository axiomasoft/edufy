<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;

/** Local consumer copy of Platform/Contracts/PartitionRetentionPort (owner: platform); availability follows the configured owner protocol. */
interface PartitionRetentionPort
{
    /** @param callable(string,CarbonImmutable,CarbonImmutable):?string $guard */
    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult;

    /** @return \Generator<int,object{school_id:string|null,category:string,newest:string}> */
    public function groups(string $partition): \Generator;

    /** @return \Generator<int,object{actor_id:string|null,newest:string}> */
    public function accountGroups(string $partition): \Generator;
}
