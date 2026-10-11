<?php

declare(strict_types=1);

namespace Moderation\Presentation\Console;

use Illuminate\Console\Command;
use Moderation\Application\Reconcile\OrphanReferences;

/** C5.1 (A3.1-5): daily owner-local reconcile of moderation rows that point at non-canonical accounts. */
final class ReconcileOrphansCommand extends Command
{
    protected $signature = 'moderation:reconcile-orphans {--no-record : report only, do not write the audit finding}';

    protected $description = 'Find moderation rows whose K1 account reference is no longer canonical (report only).';

    public function handle(OrphanReferences $orphans): int
    {
        $result = $orphans->scan(record: ! $this->option('no-record'));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
