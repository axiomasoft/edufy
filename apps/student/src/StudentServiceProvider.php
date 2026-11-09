<?php

declare(strict_types=1);

namespace App;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\ServiceProvider;

final class StudentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Identity encrypts this cookie with its own key. Student never decrypts or re-encrypts it.
        EncryptCookies::except(['identity_session']);
        config(['session.cookie' => 'student_session', 'session.secure' => true,
            'session.http_only' => true, 'session.same_site' => 'lax', 'session.path' => '/',
            'session.domain' => null, 'session.encrypt' => true]);
        if (! $this->app->environment('testing')) {
            config(['session.driver' => 'file']);
        }
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'student');
        $this->loadRoutesFrom(dirname(__DIR__).'/routes/web.php');
    }
}
