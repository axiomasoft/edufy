<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;

abstract readonly class AbstractMessengerRetentionPolicy implements RetentionPolicy
{
    public function __construct(protected TombstoneRetentionRunner|false|null $runner = null) {}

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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.lifecycle.abstractmessengerretentionpolicy.purge');
        return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->runner, \Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner::class)->purge(
            modelClass: $this->modelClass(),
            settingKey: $this->settingKey(),
            clearColumns: $this->clearColumns(),
            at: $at,
        );
    }
}
