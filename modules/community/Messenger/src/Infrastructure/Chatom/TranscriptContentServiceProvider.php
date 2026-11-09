<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Illuminate\Support\ServiceProvider;
use Messenger\Application\Ports\Content\ContentReferenceVisibility;
use Messenger\Infrastructure\Clients\Content\HttpContentReferenceVisibility;

final class TranscriptContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/content.php', 'messenger.content');
        $this->app->bind(ContentReferenceVisibility::class, HttpContentReferenceVisibility::class);
    }
}
