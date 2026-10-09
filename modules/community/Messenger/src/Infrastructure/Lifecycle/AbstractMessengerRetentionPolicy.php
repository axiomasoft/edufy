<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Database\Eloquent\Model;
use Messenger\Application\Ports\Platform\TombstoneRetention;
use Messenger\Infrastructure\Composition\OwnerAdmission;

abstract readonly class AbstractMessengerRetentionPolicy implements RetentionPolicy
{
    public function __construct(protected TombstoneRetention|false|null $runner = null) {}

    /** @return class-string<Model> */
    abstract protected function modelClass(): string;

    /** @return list<string> */
    abstract protected function clearColumns(): array;

    /** @return class-string<Model> */
    public function model(): string
    {
        return $this->modelClass();
    }

    public function mechanism(): string
    {
        return 'tombstone';
    }

    public function settingKey(): string
    {
        return 'privacy.msg_retention_days';
    }

    public function guards(): array
    {
        return ['active_complaint', 'active_sanction', 'legal_hold', 'journal_attachment'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        OwnerAdmission::require('community.infrastructure.lifecycle.abstractmessengerretentionpolicy.purge');

        return OwnerAdmission::resolve($this->runner, TombstoneRetention::class)->purge(
            modelClass: $this->modelClass(),
            settingKey: $this->settingKey(),
            clearColumns: $this->clearColumns(),
            at: $at,
        );
    }
}
