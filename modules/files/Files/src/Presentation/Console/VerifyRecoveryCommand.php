<?php

declare(strict_types=1);

namespace Files\Presentation\Console;

use Files\Application\Recovery\VerifyFileRecovery;
use Illuminate\Console\Command;

final class VerifyRecoveryCommand extends Command
{
    protected $signature = 'files:verify-recovery {--json : Emit machine-readable JSON report}';

    protected $description = 'Read-only verification of active file bytes, streaming SHA-256 digests, and GC > PITR+48h recovery window.';

    public function handle(VerifyFileRecovery $verify): int
    {
        $report = $verify->verify();

        if ($this->option('json')) {
            $this->output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Check', 'Result'], [
                ['Checked', $report['checked']],
                ['OK', $report['ok']],
                ['Missing bytes', count($report['missing_bytes'])],
                ['SHA-256 mismatches', count($report['sha256_mismatch'])],
                ['Size mismatches', count($report['size_mismatch'])],
                ['GC window valid', $report['gc_window_valid'] ? 'yes' : 'no'],
                ['Orphan candidates', $report['orphan_count']],
            ]);
        }

        return $report['missing_bytes'] === [] && $report['sha256_mismatch'] === []
            && $report['size_mismatch'] === [] && $report['gc_window_valid']
            ? self::SUCCESS
            : self::FAILURE;
    }
}
