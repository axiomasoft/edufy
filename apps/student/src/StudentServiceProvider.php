<?php

declare(strict_types=1);

namespace App;

use App\Auth\IdentityRelay;
use App\Workspace\Live\HttpStudentAssistedProcessRelay;
use App\Workspace\Live\HttpStudentTextJourneyRelay;
use App\Workspace\Live\HttpStudentVoiceContinuityRelay;
use App\Workspace\Live\HttpStudentWorkspaceRelay;
use App\Workspace\Live\StudentWireRelay;
use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\StudentTextJourneyRelayPort;
use App\Workspace\StudentVoiceContinuityRelayPort;
use App\Workspace\StudentWorkspaceRelayPort;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;

final class StudentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        require_once dirname(__DIR__).'/src/Workspace/Core/bootstrap.php';

        $this->app->scoped(StudentWireRelay::class, fn () => new StudentWireRelay(
            fn (string $owner): WireClient => $this->app->make('student.wire.'.$owner),
            $this->app->make(IdentityRelay::class),
        ));
        foreach (['ai', 'commerce', 'community', 'school', 'identity'] as $owner) {
            $this->app->singleton('student.wire.'.$owner, fn (): WireClient => $this->ownerClient($owner));
        }
        $this->app->bind(StudentWorkspaceRelayPort::class, HttpStudentWorkspaceRelay::class);
        $this->app->bind(StudentTextJourneyRelayPort::class, HttpStudentTextJourneyRelay::class);
        $this->app->bind(StudentVoiceContinuityRelayPort::class, HttpStudentVoiceContinuityRelay::class);
        $this->app->bind(StudentAssistedProcessRelayPort::class, HttpStudentAssistedProcessRelay::class);
    }

    private function ownerClient(string $owner): WireClient
    {
        $prefix = 'STUDENT_'.strtoupper($owner);
        $url = config('student.'.$owner.'_url') ?? Env::get($prefix.'_URL');
        $credential = config('student.'.$owner.'_service_credential') ?? Env::get($prefix.'_SERVICE_CREDENTIAL');
        $parts = is_string($url) ? parse_url($url) : false;
        $testing = $this->app->environment('testing') && ($parts['host'] ?? null) === '127.0.0.1';
        if (! is_array($parts) || ! isset($parts['host']) || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! is_string($credential) || preg_match('/[\r\n]/', $credential)) {
            throw new WireConfigurationError('Student wire endpoint is unconfigured for '.$owner);
        }

        $contracts = Env::get('EDUFY_WIRE_CONTRACTS') ?? dirname(__DIR__, 3).'/contracts';

        return new WireClient(new ContractCatalog($contracts), new OwnerEndpoint('student', $owner, $url, $credential, $testing));
    }

    public function boot(): void
    {
        // Identity encrypts this cookie with its own key. Student never decrypts or re-encrypts it.
        EncryptCookies::except(['identity_session']);

        $secure = match (Env::get('SESSION_SECURE_COOKIE', true)) {
            true, 'true', '1', 1 => true,
            false, 'false', '0', 0 => false,
            null, 'null', '' => null,
            default => true,
        };
        config([
            'session.cookie' => 'student_session',
            'session.secure' => $secure,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.path' => '/',
            'session.domain' => null,
            'session.encrypt' => true,
        ]);
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'student');
        $this->loadRoutesFrom(dirname(__DIR__).'/routes/web.php');
    }
}
