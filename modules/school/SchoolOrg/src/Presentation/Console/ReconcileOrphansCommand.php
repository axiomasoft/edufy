<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Console;

use Illuminate\Console\Command;
use SchoolOrg\Infrastructure\Reconcile\OrphanReferences;

/** C1.1 (A3.1-5): daily owner-local reconcile of school rows that point at non-canonical accounts. */
final class ReconcileOrphansCommand extends Command
{
    protected $signature = 'school:reconcile-orphans {--no-record : report only, do not write the audit finding}';

    protected $description = 'Find school rows whose K1 account reference is no longer canonical (report only, no CASCADE).';

    public function handle(OrphanReferences $orphans): int
    {
        $this->line(json_encode($orphans->scan(record: ! $this->option('no-record')), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
