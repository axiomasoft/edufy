<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use ContentStudio\Application\ChatTranscript\HumanAudience;
use ContentStudio\Presentation\Internal\ContentVisibilityHandler;
use ContentStudio\Presentation\Internal\ContentWireController;
use ContentStudio\Presentation\Internal\KbPassageHandler;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Support\ServiceProvider;

/** Configured Content read endpoints; no command custody or human grant from agent KB. */
final class ContentTranscriptServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (config('content.transcript.enabled') === true) {
            $this->app->make('router')->post('/internal/v1/visibility/check',
                ContentWireController::class);
        }
        if (config('content.material.enabled') === true) {
            $this->app->make('router')->post('/internal/v1/passages/read', ContentWireController::class);
        }
    }

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/transcript.php', 'content.transcript');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/material.php', 'content.material');
        $this->app->singleton(ContractCatalog::class, fn (): ContractCatalog => new ContractCatalog(dirname(base_path(), 2).'/contracts'));
        $this->app->bind(HumanAudience::class, fn (): HumanAudience => new HumanAudience(
            $this->client('identity'), $this->client('school'), $this->client('platform')));
        $this->app->singleton(function (): WireKernel {
            $catalog = $this->app->make(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'content');
            $handlers->bind('content.visibility.check', fn (OperationRequest $request) => $this->app->make(ContentVisibilityHandler::class)->read($request));
            $handlers->bind('content.passages.read', fn (OperationRequest $request) => $this->app->make(KbPassageHandler::class)->read($request));
            // Queries never use command custody. Unexpected command use refuses;
            // there is no in-memory command success or fabricated replay receipt.
            $readonly = new class implements IdempotencyRegistry
            {
                public function find(string $caller, string $operationId): ?StoredOutcome
                {
                    throw new WireException(ErrorCode::Forbidden);
                }

                public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
                {
                    throw new WireException(ErrorCode::Forbidden);
                }
            };

            /** @var list<array{caller:string,sha256:string,slot?:string,operations:list<string>,testing?:bool}> $entries */
            $entries = config('content.wire.credentials', []);

            return new WireKernel($catalog, 'content', new CredentialStore('content',
                $entries, $this->app->environment('production')), $handlers, $readonly);
        });
    }

    private function client(string $owner): WireClient
    {
        $prefix = 'CONTENT_'.strtoupper($owner);
        $url = getenv($prefix.'_URL');
        $secret = getenv($prefix.'_CREDENTIAL');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return new WireClient($this->app->make(ContractCatalog::class),
            new OwnerEndpoint('content', $owner, $url, $secret, ! $this->app->environment('production')));
    }
}
