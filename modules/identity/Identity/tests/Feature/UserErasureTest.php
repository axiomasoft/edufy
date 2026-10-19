<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Identity\Domain\Models\AuthSession;
use Identity\Domain\Models\PasswordResetToken;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UserErasureTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_erasure_deletes_sessions_and_tokens_and_a_second_run_does_not_restore_personal_data(): void
    {
        $user = User::factory()->create([
            'name' => 'Private Person',
            'phone' => '+79990000123',
            'avatar_url' => 'private-photo',
            'birth_date' => '2010-01-01',
        ]);
        $email = $user->email;
        AuthSession::query()->insert([
            'id' => 'erasure-session',
            'user_id' => $user->id,
            'ip_address' => '192.0.2.1',
            'user_agent' => 'private-device',
            'payload' => 'private session',
            'last_activity' => time(),
        ]);
        PasswordResetToken::query()->insert(['email' => $email, 'token' => 'private-token']);

        $handler = app(IdentityErasureHandler::class);
        $handler->erase(subjectUserId: $user->id);
        $handler->erase(subjectUserId: $user->id);

        $erased = User::withTrashed()->findOrFail($user->id);
        $this->assertNotNull($erased->deleted_at);
        $this->assertSame('', $erased->name);
        $this->assertNull($erased->phone);
        $this->assertNull($erased->birth_date);
        $this->assertNull($erased->avatar_url);
        $this->assertSame('erased+'.$erased->id.'@invalid.example', $erased->email);
        $this->assertFalse(User::query()->whereKey($erased->id)->exists());
        $this->assertSame(0, AuthSession::query()->where('user_id', $erased->id)->count());
        $this->assertSame(0, PasswordResetToken::query()->where('email', $email)->count());
    }
}
