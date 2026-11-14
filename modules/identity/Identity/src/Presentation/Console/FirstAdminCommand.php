<?php

declare(strict_types=1);

namespace Identity\Presentation\Console;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\BootstrapAdmin;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Identity-owned half of the former root `edufy:bootstrap`. Creates (or confirms) the first platform
 * administrator; idempotent — a re-run with the same email returns the same account and never changes its
 * credential. Prints a machine-readable `admin_id=<uuid>` line for tools/bin/install.
 */
final class FirstAdminCommand extends Command
{
    protected $signature = 'identity:first-admin
        {--email= : Email of the first platform administrator}
        {--credential-file= : Path to a 0600 file containing the initial credential}
        {--fail-after= : Test-only fault point: admin}';

    protected $description = 'Create the first platform administrator (idempotent, owner: identity)';

    public function handle(BootstrapAdmin $admins, TenantContext $tenant): int
    {
        $credential = null;
        try {
            $email = $this->requiredOption('email');
            $fault = $this->option('fail-after');
            if ($fault !== null && (! app()->environment('testing') || $fault !== 'admin')) {
                throw new RuntimeException('--fail-after is available only in isolated tests.');
            }
            $credential = $this->readCredential($this->requiredOption('credential-file'));

            $adminId = $tenant->runFor(TenantKey::platform(), fn (): string => DB::transaction(function () use ($admins, $email, $credential, $fault): string {
                DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['edufy-identity-first-admin']);
                $adminId = $admins->ensure(email: $email, credential: $credential);
                if ($fault === 'admin') {
                    throw new RuntimeException('Injected fault after admin.');
                }

                return $adminId;
            }));

            $this->line("admin_id={$adminId}");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($this->safeMessage($exception, $credential));

            return self::FAILURE;
        }
    }

    /** QueryException interpolates bound password hashes; the bootstrap secret must not be echoed either. */
    private function safeMessage(Throwable $exception, #[SensitiveParameter] ?string $credential): string
    {
        if ($exception instanceof QueryException) {
            return 'Identity bootstrap failed.';
        }
        $message = $exception->getMessage();
        if ($credential !== null && $credential !== '' && str_contains($message, $credential)) {
            return 'Identity bootstrap failed.';
        }

        return $message;
    }

    private function requiredOption(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("--{$name} is required.");
        }

        return trim($value);
    }

    private function readCredential(string $path): string
    {
        if (is_link($path) || ! is_file($path) || ! is_readable($path)
            || (fileperms($path) & 0777) !== 0600
            || fileowner($path) !== posix_geteuid()) {
            throw new RuntimeException('Credential file must be a readable, current-user-owned regular file with mode 0600.');
        }

        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            throw new RuntimeException('Unable to read credential file.');
        }

        return rtrim($contents, "\r\n");
    }
}
