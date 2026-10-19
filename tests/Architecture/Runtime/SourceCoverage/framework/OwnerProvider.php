<?php

declare(strict_types=1);

namespace SourceGateFixture;

use Illuminate\Support\ServiceProvider;

// Real registration of original owner targets; unavailable substitution belongs to runtime.
final class OwnerProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->selection->isProcess('http')) {
            $this->app['router']->get('pending-proof', Controller::class.'@invoke');
        }
        if ($this->app->selection->isProcess('console')) {
            $this->commands([ConsoleCommand::class]);
        }
    }
}
