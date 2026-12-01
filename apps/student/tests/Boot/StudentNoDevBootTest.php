<?php

declare(strict_types=1);

namespace Tests\Boot;

use App\StudentServiceProvider;
use App\Workspace\Live\HttpStudentAssistedProcessRelay;
use App\Workspace\Live\HttpStudentTextJourneyRelay;
use App\Workspace\Live\HttpStudentVoiceContinuityRelay;
use App\Workspace\Live\HttpStudentWorkspaceRelay;
use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\StudentTextJourneyRelayPort;
use App\Workspace\StudentVoiceContinuityRelayPort;
use App\Workspace\StudentWorkspaceRelayPort;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use PHPUnit\Framework\TestCase;

final class StudentNoDevBootTest extends TestCase
{
    protected function tearDown(): void
    {
        HandleExceptions::flushState($this);
        parent::tearDown();
    }

    public function test_production_wire_dependency_and_default_relay_bindings(): void
    {
        $base = dirname(__DIR__, 2);
        $composer = json_decode(file_get_contents($base.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(file_get_contents($base.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('dev-main', $composer['require']['edufy/wire']);
        self::assertContains('edufy/wire', array_column($lock['packages'], 'name'));
        self::assertTrue(InstalledVersions::isInstalled('edufy/wire', includeDevRequirements: false));

        $app = require $base.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        self::assertInstanceOf(StudentServiceProvider::class, $app->getProvider(StudentServiceProvider::class));

        foreach ([
            StudentWorkspaceRelayPort::class => HttpStudentWorkspaceRelay::class,
            StudentTextJourneyRelayPort::class => HttpStudentTextJourneyRelay::class,
            StudentVoiceContinuityRelayPort::class => HttpStudentVoiceContinuityRelay::class,
            StudentAssistedProcessRelayPort::class => HttpStudentAssistedProcessRelay::class,
        ] as $port => $implementation) {
            self::assertSame($implementation, $app->make($port)::class);
        }
    }
}
