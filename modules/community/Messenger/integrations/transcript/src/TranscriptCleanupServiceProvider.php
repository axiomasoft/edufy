<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\TranscriptServiceProvider;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\ServiceProvider;

/** Optional existing relay binding. No scheduler, assistant principal, human credential or key resolver is installed. */
final class TranscriptCleanupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('messenger.chatom.cleanup.enabled') !== true || ! $this->app->bound(TranscriptCleanupJobs::class)) {
            throw new CapabilityUnavailable('community.chatom.cleanup', 'platform', 'exact_cleanup_job_resolver_required');
        }
        $this->app->register(TranscriptServiceProvider::class);
        $this->app->bind(SourceInvalidator::class, fn (): TranscriptCleanupJobs => $this->app->make(TranscriptCleanupJobs::class));
    }
}
