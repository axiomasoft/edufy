<?php

declare(strict_types=1);

namespace Edufy\Runtime\Console;

use Edufy\Runtime\Observability\ProgressHeartbeat;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class ProgressCheckCommand extends Command
{
    protected $signature = 'runtime:progress-check {role : worker|scheduler} {--max-age=120 : Maximum heartbeat age in seconds} {--path= : Explicit heartbeat file path}';

    public function handle(ServiceIdentity $service, ProgressHeartbeat $heartbeat): int
    {
        $role = $this->argument('role');
        $maxAge = filter_var($this->option('max-age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $invalidReason = match (true) {
            ! in_array($role, ['worker', 'scheduler'], true) => 'invalid_role',
            $maxAge === false => 'invalid_max_age',
            default => null,
        };

        $path = $this->option('path');
        $heartbeat = $path === null ? $heartbeat : new ProgressHeartbeat($path);
        $result = $invalidReason === null
            ? $heartbeat->check($service->id, $role, $maxAge)
            : ['ok' => false, 'reason' => $invalidReason, 'age_seconds' => null];

        $this->output->writeln(json_encode([
            'service' => $service->id,
            'role' => $role,
            'status' => $result['ok'] ? 'ok' : 'fail',
            'reason' => $result['reason'],
            'age_seconds' => $result['age_seconds'],
            'max_age_seconds' => $maxAge === false ? null : $maxAge,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return match (true) {
            $invalidReason !== null => self::INVALID,
            $result['ok'] => self::SUCCESS,
            default => self::FAILURE,
        };
    }
}
