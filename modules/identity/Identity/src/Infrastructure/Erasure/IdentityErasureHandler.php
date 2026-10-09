<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Erasure;

use Identity\Domain\Models\AuthSession;
use Identity\Domain\Models\PasswordResetToken;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class IdentityErasureHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $changed = DB::transaction(callback: function () use ($subjectUserId): int {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($subjectUserId);
            // Повтор также отзывает учётные данные; обязательные поля получают значения без ПДн.
            /** @var string $email */
            $email = $user->getRawOriginal('email');
            PasswordResetToken::query()->where('email', $email)->delete();
            AuthSession::query()->where('user_id', $subjectUserId)->delete();
            $user->forceFill(['name' => '', 'email' => 'erased+'.$subjectUserId.'@invalid.example', 'avatar_url' => null, 'birth_date' => null, 'phone' => null, 'is_platform_admin' => false, 'email_verified_at' => null, 'password' => Hash::make(Str::random(64)), 'remember_token' => null, 'deleted_at' => $user->deleted_at ?? now()])->save();

            return 1;
        });

        return new ErasureReport(action: 'deactivate', counts: ['users_deactivated' => $changed]);
    }
}
