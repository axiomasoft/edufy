<?php

declare(strict_types=1);

namespace App;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;

final class StudentServiceProvider extends ServiceProvider
{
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
