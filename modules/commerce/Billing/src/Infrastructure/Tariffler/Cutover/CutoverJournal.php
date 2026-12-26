<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Cutover;

use Illuminate\Support\Facades\DB;
use LogicException;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CommandJournal;
use Throwable;

final class CutoverJournal
{
    private static function identity(string $account): array
    {
        return ['space_id' => config('tariffler.space_id'), 'account_id' => $account];
    }

    public static function entry(string $account): ?object
    {
        return CentralConnection::database()->table('trf_cutover_journal')->where(self::identity($account))->first();
    }

    public static function record(string $account, string $writer, ?string $grant, ?string $rollback): void
    {
        CentralConnection::database()->table('trf_cutover_journal')->updateOrInsert(self::identity($account), [
            'writer_owner' => $writer, 'grant_uuid' => $grant, 'rollback_receipt_id' => $rollback, 'updated_at' => now(),
        ]);
    }

    public static function atomic(callable $work): mixed
    {
        $db = CentralConnection::database();
        if ($db !== DB::connection('commerce') || $db->transactionLevel() !== 0) {
            throw new LogicException('Cutover must own the outer commerce transaction');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::usingConnection('commerce', fn () => $db->transaction(function () use ($work, $db) {
                    $db->statement("SET LOCAL lock_timeout = '3s'");

                    return $work($db);
                }));
            } catch (Throwable $error) {
                if ($attempt >= 3 || ! CommandJournal::hasSqlState($error, '40P01', '55P03')) {
                    throw $error;
                }
                usleep($attempt * 25000);
            }
        }
    }
}
