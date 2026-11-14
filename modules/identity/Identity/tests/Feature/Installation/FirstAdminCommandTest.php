<?php

declare(strict_types=1);

// Identity half of the former root tests/Feature/Installation/CleanInstallTest.php (SC-ONBOARD-001 and the
// credential/promotion rules) against the owner command identity:first-admin. The cross-step re-run contract lives
// in tools/tests/install-rerun.sh.

use Identity\Contracts\BootstrapAdmin;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->credentialPath = storage_path('first-admin-credential');
    file_put_contents($this->credentialPath, bin2hex(random_bytes(20)));
    chmod($this->credentialPath, 0600);
    $this->options = ['--email' => 'owner@example.test', '--credential-file' => $this->credentialPath];
});

it('SC-ONBOARD-001 rolls back the admin fault point and a retry keeps the first credential', function (): void {
    expect(Artisan::call('identity:first-admin', $this->options + ['--fail-after' => 'admin']))->toBe(1)
        ->and(User::query()->where('is_platform_admin', true)->count())->toBe(0);

    $initialCredential = file_get_contents($this->credentialPath);
    expect(Artisan::call('identity:first-admin', $this->options))->toBe(0);
    $admin = User::query()->where('email', 'owner@example.test')->firstOrFail();
    expect(Artisan::output())->toContain('admin_id='.$admin->id);
    $passwordHash = $admin->password;

    file_put_contents($this->credentialPath, bin2hex(random_bytes(20)));
    chmod($this->credentialPath, 0600);
    expect(Artisan::call('identity:first-admin', $this->options))->toBe(0)
        ->and(User::query()->where('is_platform_admin', true)->count())->toBe(1)
        ->and($admin->fresh()->password)->toBe($passwordHash)
        ->and(Hash::check($initialCredential, $admin->fresh()->password))->toBeTrue();
});

it('rejects loose credential permissions and never promotes an existing account', function (): void {
    chmod($this->credentialPath, 0644);
    expect(Artisan::call('identity:first-admin', $this->options))->toBe(1)
        ->and(User::query()->where('is_platform_admin', true)->exists())->toBeFalse();

    chmod($this->credentialPath, 0600);
    $existing = User::factory()->create(['email' => 'owner@example.test', 'is_platform_admin' => false]);
    expect(Artisan::call('identity:first-admin', $this->options))->toBe(1)
        ->and($existing->fresh()->is_platform_admin)->toBeFalse();
});

it('accepts --fail-after only in the testing environment and only for its own step', function (): void {
    expect(Artisan::call('identity:first-admin', $this->options + ['--fail-after' => 'school']))->toBe(1)
        ->and(User::query()->where('is_platform_admin', true)->exists())->toBeFalse();
});

it('redacts the loaded bootstrap credential and SQL password hash on failure', function (): void {
    $credential = (string) file_get_contents($this->credentialPath);
    foreach ([new RuntimeException('Cannot bootstrap '.$credential), new QueryException(
        'pgsql', 'insert into users (password) values (?)', ['secret-password-hash'], new RuntimeException('write failed'),
    )] as $failure) {
        app()->instance(BootstrapAdmin::class, new class($failure) implements BootstrapAdmin
        {
            public function __construct(private Throwable $failure) {}

            public function ensure(string $email, #[SensitiveParameter] string $credential): string
            {
                throw $this->failure;
            }
        });
        expect(Artisan::call('identity:first-admin', $this->options))->toBe(1)
            ->and(trim(Artisan::output()))->toBe('Identity bootstrap failed.')
            ->and(Artisan::output())->not->toContain($credential)
            ->and(Artisan::output())->not->toContain('secret-password-hash');
    }
});
