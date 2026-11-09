<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Platform\Application\Lifecycle\TranscriptCleanupGrants;
use Platform\Domain\Models\TranscriptCleanupGrant;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('platform');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    $grants = app(TranscriptCleanupGrants::class);

    if ($input['action'] === 'issue') {
        return $grants->issue($input['job'], $input['seconds'] ?? 300);
    }

    if ($input['action'] === 'issue_cli') {
        $directory = storage_path('cleanup-credential-'.bin2hex(random_bytes(8)));
        mkdir($directory, 0700);
        $manifest = $directory.'/job.json';
        $credential = $directory.'/credential.json';
        $target = $directory.'/existing-target';
        file_put_contents($manifest, json_encode($input['job'], JSON_THROW_ON_ERROR));

        try {
            $before = TranscriptCleanupGrant::query()->count();
            $refusals = [];
            foreach (['existing', 'symlink'] as $kind) {
                $sentinel = 'unchanged-'.$kind;
                file_put_contents($kind === 'existing' ? $credential : $target, $sentinel);
                if ($kind === 'symlink') {
                    symlink($target, $credential);
                }
                $refused = false;
                try {
                    Artisan::call('transcript-cleanup:grant', ['school' => $input['school'], 'manifest' => $manifest, 'credential-file' => $credential]);
                } catch (Throwable) {
                    $refused = true;
                }
                $refusals[$kind.'_destination_refused'] = $refused
                    && file_get_contents($credential) === $sentinel && TranscriptCleanupGrant::query()->count() === $before;
                unlink($credential);
                if ($kind === 'symlink') {
                    unlink($target);
                }
            }
            $exit = Artisan::call('transcript-cleanup:grant', ['school' => $input['school'], 'manifest' => $manifest, 'credential-file' => $credential]);
            $grant = json_decode(file_get_contents($credential), true, flags: JSON_THROW_ON_ERROR);

            return $grant + $refusals + ['cli_exit' => $exit, 'file_mode' => fileperms($credential) & 0777,
                'token_in_stdout' => str_contains(Artisan::output(), $grant['token']),
                'staging_clean' => glob($directory.'/.transcript-cleanup-*') === []];
        } finally {
            if (is_file($credential)) {
                unlink($credential);
            }
            if (is_file($target)) {
                unlink($target);
            }
            unlink($manifest);
            rmdir($directory);
        }
    }

    if ($input['action'] === 'revoke') {
        $grants->revoke($input['id']);

        return ['revoked' => true];
    }

    throw new RuntimeException('Unknown owning cleanup authority fixture action.');
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
