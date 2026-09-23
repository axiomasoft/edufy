<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;

abstract readonly class AbstractMessengerRetentionPolicy implements RetentionPolicy
{
    public function __construct(protected TombstoneRetentionRunner $runner) {}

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
        return $this->runner->purge(
            modelClass: $this->modelClass(),
            settingKey: $this->settingKey(),
            clearColumns: $this->clearColumns(),
            at: $at,
        );
    }
}
