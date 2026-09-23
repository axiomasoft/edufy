<?php

namespace Clubs;

use Clubs\Application\Membership\ClubMembershipWriteGuard;
use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Infrastructure\Erasure\ClubRetainHandler;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ClubsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: ClubMembershipService::class, concrete: ClubMembershipWriter::class);
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(
            contour: 'org_clubs',
            handler: ClubRetainHandler::class,
            models: [Club::class, ClubStaff::class, ClubMember::class, ClubSchedule::class, ClubSession::class, ClubAttendance::class],
            retentionBasis: 'DP-08 §2.3: история участия и посещаемости секций сохраняется как учебный факт.',
        );

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(fn (string $sql) => $this->app->make(ClubMembershipWriteGuard::class)->check(sql: $sql, connection: $event->connection));
        });

        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
