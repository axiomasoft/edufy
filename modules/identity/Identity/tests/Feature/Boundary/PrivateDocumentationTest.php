<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Identity\Presentation\Http\PrivateDocumentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PrivateDocumentationTest extends TestCase
{
    use RefreshDatabase;

    private string $artifacts;

    private const string PASSWORD = 'documentation-test-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artifacts = sys_get_temp_dir().'/identity-docs-'.bin2hex(random_bytes(12));
        mkdir($this->artifacts.'/site/guide', 0700, true);
        $files = ['index.html' => ['text/html; charset=utf-8', 'private home'],
            'guide/index.html' => ['text/html; charset=utf-8', 'private guide'],
            'guide/topic.html' => ['text/html; charset=utf-8', 'private topic'],
            'guide/@search.js' => ['text/javascript; charset=utf-8', 'private search']];
        foreach ($files as $name => [$mime, $body]) {
            file_put_contents($this->artifacts.'/site/'.$name, $body);
            $manifest[$name] = ['mime' => $mime, 'sha256' => hash('sha256', $body)];
        }
        file_put_contents($this->artifacts.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->app->instance(PrivateDocumentation::class, new PrivateDocumentation($this->artifacts));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->artifacts);
        parent::tearDown();
    }

    public function test_guest_login_reopens_the_page_and_signed_in_display_checks_current_authority(): void
    {
        $guest = $this->get('/documentation/guide/topic');
        $guest->assertStatus(302)->assertHeader('Location', '/documentation/login?next=%2Fdocumentation%2Fguide%2Ftopic');
        self::assertTrue($guest->headers->hasCacheControlDirective('no-store'));
        $guestHead = $this->head('/documentation/guide/@search.js')->assertStatus(302)->assertContent('');
        self::assertTrue($guestHead->headers->hasCacheControlDirective('no-store'));
        $admin = $this->user(true);
        $this->login($admin, '/documentation/guide/topic')->assertHeader('Location', '/documentation/guide/topic');

        $this->get('/documentation/')->assertOk()->assertContent('private home');
        $this->get('/documentation/guide/')->assertOk()->assertContent('private guide');
        $this->get('/documentation/guide/topic')->assertOk()->assertContent('private topic');
        $asset = $this->get('/documentation/guide/@search.js');
        $asset->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8')->assertContent('private search');
        $asset->assertStreamedContent('private search');
        self::assertTrue($asset->headers->hasCacheControlDirective('no-store'));
        $this->head('/documentation/guide/@search.js')->assertOk()->assertContent('');
        $admin->update(['is_platform_admin' => false]);
        $this->get('/documentation/guide/@search.js')->assertForbidden()->assertDontSee('private search');
        $denied = $this->head('/documentation/guide/topic')->assertForbidden()->assertContent('');
        self::assertTrue($denied->headers->hasCacheControlDirective('no-store'));
        $admin->update(['is_platform_admin' => true]);
        $admin->forceFill(['blocked_at' => now()])->save();
        $this->get('/documentation/')->assertStatus(302)->assertDontSee('private home');
    }

    public function test_csrf_invalid_login_safe_redirect_and_durable_logout(): void
    {
        $admin = $this->user(true);
        $this->get('/documentation/login')->assertOk()->assertSee('Sign in to Edufy');
        $this->post('/documentation/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertStatus(419);
        $token = $this->formToken('/documentation/login');
        $this->post('/documentation/login', ['email' => $admin->email, 'password' => 'wrong', '_token' => $token])
            ->assertStatus(401)->assertSee('Unable to sign in')->assertDontSee('private home');
        $this->login($admin, '//redirect.invalid/documentation/')->assertHeader('Location', '/documentation/');
        $this->get('/identity/session')->assertOk()->assertJsonPath('account_id', $admin->id);
        $this->post('/documentation/logout')->assertStatus(419);
        $token = $this->formToken('/documentation/logout');
        $this->post('/documentation/logout', ['_token' => $token])->assertStatus(303)->assertHeader('Location', '/documentation/login');
        $this->get('/documentation/')->assertStatus(302);
        self::assertNotNull(LoginSession::query()->where('account_id', $admin->id)->value('revoked_at'));
    }

    public function test_authenticated_non_admin_and_an_expired_or_revoked_session_cannot_read_assets(): void
    {
        $this->login($this->user(false));
        $this->get('/documentation/')->assertForbidden();
        $admin = $this->user(true);
        $this->login($admin);
        LoginSession::query()->where('account_id', $admin->id)->update(['expires_at' => now()->subMinute()]);
        $this->head('/documentation/guide/@search.js')->assertStatus(302);
        $this->login($admin);
        LoginSession::query()->where('account_id', $admin->id)->update(['revoked_at' => now()]);
        $this->get('/documentation/guide/@search.js')->assertStatus(302);
    }

    public function test_only_manifested_files_with_their_original_bytes_and_allowed_mime_are_served(): void
    {
        $this->login($this->user(true));
        file_put_contents($this->artifacts.'/site/extra.html', 'unlisted');
        $this->get('/documentation/extra.html')->assertNotFound();
        $this->get('/documentation/manifest.json')->assertNotFound();
        file_put_contents($this->artifacts.'/site/index.html', 'changed');
        $this->get('/documentation/')->assertNotFound()->assertDontSee('changed');
        rename($this->artifacts.'/site/guide/topic.html', $this->artifacts.'/outside');
        symlink($this->artifacts.'/outside', $this->artifacts.'/site/guide/topic.html');
        $this->get('/documentation/guide/topic')->assertNotFound()->assertDontSee('private topic');
        file_put_contents($this->artifacts.'/manifest.json', json_encode(['guide/@search.js' => [
            'mime' => 'text/html; charset=utf-8', 'sha256' => hash('sha256', 'private search')]], JSON_THROW_ON_ERROR));
        $this->get('/documentation/guide/@search.js')->assertNotFound();
    }

    public function test_accel_redirect_mode_returns_empty_body_and_internal_redirect_headers_only_for_platform_admin(): void
    {
        $this->app->instance(PrivateDocumentation::class, new PrivateDocumentation($this->artifacts, true));
        $asset = '/documentation/guide/@search.js';
        $guest = $this->get($asset)->assertStatus(302)
            ->assertHeader('Location', '/documentation/login?next=%2Fdocumentation%2Fguide%2F%40search.js')
            ->assertHeaderMissing('X-Accel-Redirect');
        $this->assertPrivateNoStore($guest);

        $this->login($this->user(false));
        $this->assertPrivateNoStore($this->get($asset)->assertForbidden()->assertHeaderMissing('X-Accel-Redirect'));

        $admin = $this->user(true);
        $this->login($admin);
        $html = $this->get('/documentation/')->assertOk()->assertContent('')
            ->assertHeader('X-Accel-Redirect', '/_internal_docs/index.html')
            ->assertHeader('X-Accel-Buffering', 'no')
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertHeader('Content-Security-Policy')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertPrivateNoStore($html);
        $js = $this->get($asset)->assertOk()->assertContent('')
            ->assertHeader('X-Accel-Redirect', '/_internal_docs/guide/%40search.js')
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertPrivateNoStore($js);

        $admin->update(['is_platform_admin' => false]);
        $this->assertPrivateNoStore($this->get($asset)->assertForbidden()->assertHeaderMissing('X-Accel-Redirect'));
        LoginSession::query()->where('account_id', $admin->id)->update(['revoked_at' => now()]);
        $this->assertPrivateNoStore($this->get($asset)->assertStatus(302)->assertHeaderMissing('X-Accel-Redirect'));
    }

    public function test_accel_redirect_mode_blocks_traversal_unlisted_tampered_and_symlink_without_emitting_redirect(): void
    {
        $site = new PrivateDocumentation($this->artifacts, true);
        $this->app->instance(PrivateDocumentation::class, $site);
        $this->login($this->user(true));
        file_put_contents($this->artifacts.'/site/extra.html', 'unlisted');
        file_put_contents($this->artifacts.'/site/index.html', 'changed');
        rename($this->artifacts.'/site/guide/topic.html', $this->artifacts.'/outside');
        symlink($this->artifacts.'/outside', $this->artifacts.'/site/guide/topic.html');

        foreach (['../manifest.json', '..%2fmanifest.json', 'manifest.json', 'extra.html', '', 'guide/topic.html'] as $path) {
            $response = $this->get('/documentation/'.$path)->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
            $this->assertPrivateNoStore($response);
        }

        // These checks run without the HTTP middleware supplying cache headers.
        foreach (['../manifest.json', '..%2fmanifest.json'] as $path) {
            $response = TestResponse::fromBaseResponse($site->read($path));
            $this->assertPrivateNoStore($response->assertNotFound()->assertHeaderMissing('X-Accel-Redirect'));
        }
    }

    private function assertPrivateNoStore(TestResponse $response): void
    {
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    private function user(bool $admin): User
    {
        return User::factory()->create(['is_platform_admin' => $admin, 'password' => Hash::make(self::PASSWORD)]);
    }

    private function login(User $user, string $next = '/documentation/'): TestResponse
    {
        $token = $this->formToken('/documentation/login');
        $response = $this->post('/documentation/login', ['_token' => $token, 'email' => $user->email,
            'password' => self::PASSWORD, 'next' => $next])->assertStatus(303);
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());

        return $response;
    }

    private function formToken(string $url): string
    {
        $form = $this->get($url)->assertOk();
        $this->withCookie(config('session.cookie'), $form->getCookie(config('session.cookie'))->getValue());
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $form->getContent(), $matches));

        return $matches[1];
    }
}
