<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Auth\IdentityRelay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Explicit transport fault fixtures, not host boundary evidence. */
final class StudentAuthTransportTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        config(['student.auth_enabled' => true, 'student.identity_url' => 'https://identity.test',
            'student.identity_service_credential' => 'fixture-machine-secret']);
    }

    public function test_unknown_pending_malformed_redirect_and_unavailable_replies_are_fail_closed(): void
    {
        foreach ([[202, ['status' => 'pending']], [200, ['outcome' => 'unknown']], [200, ['status' => 'done']],
            [302, []], [503, ['private_text' => 'fixture-private-text']]] as [$status, $body]) {
            Http::fake(['*' => Http::response($body, $status, ['Location' => 'https://foreign.test'])]);
            $reply = $this->withUnencryptedCookie('identity_session', 'fixture-identity-cookie')->postJson('/student-api/v1/auth/community/exchange');
            $reply->assertStatus(503)->assertExactJson(['state' => 'unavailable']);
            $reply->assertHeader('Cache-Control', 'no-store, private');
            self::assertStringNotContainsString('fixture-private-text', $reply->getContent());
            Http::assertSentCount(1);
        }
    }

    public function test_only_identity_cookie_and_csrf_cross_relay_and_only_machine_and_actor_cross_validate(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->withUnencryptedCookie('identity_session', 'fixture-identity-cookie')
            ->withUnencryptedCookie('content_session', 'private-content-cookie')
            ->withHeaders(['Authorization' => 'Bearer private-browser-bearer', 'X-CSRF-TOKEN' => 'FixtureCsrf',
                'X-Do-Not-Forward' => 'private-header', 'X-Actor-Credential' => 'forged'])
            ->postJson('/student-api/v1/auth/ai/exchange')->assertStatus(503);
        Http::assertSent(function ($request) {
            self::assertSame(['identity_session=fixture-identity-cookie'], $request->header('Cookie'));
            self::assertSame(['Bearer fixture-machine-secret'], $request->header('Authorization'));
            self::assertSame(['FixtureCsrf'], $request->header('X-CSRF-TOKEN'));
            self::assertFalse($request->hasHeader('X-Do-Not-Forward'));
            self::assertFalse($request->hasHeader('X-Actor-Credential'));
            self::assertSame(['audience' => 'ai'], $request->data()['payload']);
            self::assertNull($request->data()['actor_credential']);

            return true;
        });
        Http::fake(['*' => Http::response([], 503)]);
        app(IdentityRelay::class)->csrf('opaque+cookie/=');
        Http::assertSent(fn ($request) => $request->header('Cookie') === ['identity_session=opaque%2Bcookie%2F%3D']);
        Http::fake(['*' => Http::response([], 503)]);
        app(IdentityRelay::class)->validate('community', 'fixture-actor-secret');
        Http::assertSent(function ($request) {
            self::assertFalse($request->hasHeader('Cookie'));
            self::assertFalse($request->hasHeader('X-CSRF-TOKEN'));
            self::assertSame('fixture-actor-secret', $request->data()['actor_credential']);

            return true;
        });
    }

    public static function unsafeCookies(): array
    {
        return [['identity_session=bad; Path=/; HttpOnly; SameSite=Lax'],
            ['identity_session=bad; Path=/; Secure; SameSite=Lax'],
            ['identity_session=bad; Path=/; Secure; HttpOnly; SameSite=None'],
            ['identity_session=bad; Domain=identity.test; Path=/; Secure; HttpOnly; SameSite=Lax'],
            ['identity_session=bad; Path=/internal; Secure; HttpOnly; SameSite=Lax']];
    }

    #[DataProvider('unsafeCookies')]
    public function test_insecure_or_foreign_cookie_attributes_are_never_downgraded(string $cookie): void
    {
        Http::fake(['*' => Http::response(['csrf_token' => str_repeat('a', 40)], 200, ['Set-Cookie' => $cookie])]);
        $this->getJson('/identity/csrf')->assertStatus(503)->assertExactJson(['state' => 'unavailable']);
    }

    public function test_extra_owner_cookies_and_private_response_fields_are_filtered(): void
    {
        Http::fake(['*' => Http::response(['csrf_token' => str_repeat('a', 40), 'private_text' => 'fixture-private-text'], 200,
            ['Set-Cookie' => ['identity_session=opaque; Path=/; Secure; HttpOnly; SameSite=Lax',
                'foreign_session=private; Path=/; Secure; HttpOnly; SameSite=Lax'],
                'X-Private-Header' => 'fixture-private-header'])]);
        $reply = $this->getJson('/identity/csrf')->assertOk()->assertExactJson(['csrf_token' => str_repeat('a', 40)]);
        self::assertFalse($reply->headers->has('X-Private-Header'));
        foreach ($reply->headers->getCookies() as $cookie) {
            self::assertContains($cookie->getName(), ['identity_session', 'student_session']);
            self::assertTrue($cookie->isSecure());
            self::assertTrue($cookie->isHttpOnly());
        }
    }

    public function test_disabled_surface_and_disallowed_owner_urls_never_send_network_requests(): void
    {
        Http::fake();
        config(['student.auth_enabled' => false]);
        $this->getJson('/identity/session')->assertStatus(503);
        Http::assertNothingSent();
        config(['student.auth_enabled' => true]);
        foreach (['http://identity.test', 'https://identity.test/internal', 'https://user:secret@identity.test',
            'https://identity.test?url=foreign', 'https://identity.test#foreign'] as $url) {
            config(['student.identity_url' => $url]);
            $this->getJson('/identity/session')->assertStatus(503);
        }
        Http::assertNothingSent();
    }

    public function test_current_pending_unknown_and_malformed_facts_discard_custody_without_exchange_fallback(): void
    {
        $expires = now()->addSeconds(60)->utc()->format('Y-m-d\TH:i:s\Z');
        $facts = ['account_id' => (string) Str::uuid(), 'expires_at' => $expires,
            'session_revision' => 1, 'principal_revision' => 1];
        foreach ([[202, ['status' => 'pending']], [200, ['status' => 'done', 'outcome' => 'unknown', 'data' => ['result' => $facts]]],
            [200, ['status' => 'done', 'data' => ['result' => [...$facts, 'principal_revision' => '1']]]]] as [$status, $body]) {
            Http::fake(['*' => Http::response($body, $status)]);
            $this->withSession(['identity_proof' => ['audience' => 'community', 'credential' => 'fixture-actor-secret',
                'expires_at' => $expires, 'cookie_hash' => hash('sha256', 'fixture-cookie')]])
                ->withUnencryptedCookie('identity_session', 'fixture-cookie')
                ->getJson('/student-api/v1/auth/community')->assertStatus(503)->assertExactJson(['state' => 'unavailable']);
            $this->getJson('/student-api/v1/auth/community')->assertStatus(401);
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => str_ends_with($request->url(), '/internal/v1/principals/validate'));
        }
    }

    public function test_transport_exception_never_exposes_request_text_or_credentials(): void
    {
        Http::fake(fn () => throw new \RuntimeException('fixture-machine-secret fixture-private-password fixture-private-text'));
        $reply = $this->withUnencryptedCookie('identity_session', 'fixture-cookie')->postJson('/identity/login', [
            'email' => 'fixture@example.test', 'password' => 'fixture-private-password']);
        $reply->assertStatus(503)->assertExactJson(['state' => 'unavailable']);
    }

    public function test_blade_shows_only_auth_controls_and_serves_no_private_bootstrap_payload(): void
    {
        $reply = $this->get('/')->assertOk();
        foreach (['apps/student/resources/css/auth.css', 'apps/student/resources/js/auth.js'] as $entry) {
            $url = app(Vite::class)->asset($entry);
            $reply->assertSee($url, false);
            self::assertFileExists(public_path(ltrim(parse_url($url, PHP_URL_PATH), '/')));
        }
        $reply->assertSee('Войдите в учебное пространство')->assertSee('type="password"', false)
            ->assertDontSee('fixture-machine-secret')->assertDontSee('actor_credential');
    }
}
