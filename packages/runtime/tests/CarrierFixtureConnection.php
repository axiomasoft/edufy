<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use PDO;
use PDOException;
use RuntimeException;

/**
 * SQLite stand-in for the service connection: the carrier metrics SQL is PostgreSQL-only, so the aggregate
 * queries are answered from canned rows (and recorded) while everything else (hasTable, select 1) runs on SQLite.
 */
final class CarrierFixtureConnection extends SQLiteConnection
{
    /** @var list<string> */
    public array $queries = [];

    public ?object $outbox = null;

    public ?object $inbox = null;

    public ?object $consumerDeliveries = null;

    public ?string $failConsumerSqlState = null;

    public bool $failPing = false;

    public bool $failMetrics = false;

    public static function install(Application $app, string $name = 'carrier_fixture'): self
    {
        $config = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'search_path' => 'school'];
        $app['config']->set("database.connections.{$name}", $config);
        $db = $app->make(DatabaseManager::class);
        $connection = new self(new PDO('sqlite::memory:'), ':memory:', '', ['name' => $name] + $config);
        $db->extend($name, static fn (): self => $connection);
        $db->setDefaultConnection($name);

        return $connection;
    }

    public function withOutbox(int $pending, int $delivering, int $dead, int $oldest): self
    {
        $this->statement('create table carrier_outbox (id text primary key, status text, occurred_at text)');
        $this->outbox = (object) ['pending' => $pending, 'delivering' => $delivering, 'dead' => $dead, 'oldest' => $oldest];

        return $this;
    }

    public function withInbox(int $total, int $recent): self
    {
        $this->statement('create table carrier_inbox (id text primary key, processed_at text)');
        $this->inbox = (object) ['total' => $total, 'recent' => $recent];

        return $this;
    }

    public function withConsumerDeliveries(
        int $pendingReady = 0,
        int $pendingOutOfOrder = 0,
        int $leased = 0,
        int $deadExhausted = 0,
        int $deadQuarantined = 0,
        int $oldestPendingAgeSeconds = 0,
    ): self {
        $this->consumerDeliveries = (object) [
            'pending_ready' => $pendingReady,
            'pending_out_of_order' => $pendingOutOfOrder,
            'leased' => $leased,
            'dead_exhausted' => $deadExhausted,
            'dead_quarantined' => $deadQuarantined,
            'oldest_pending_age_seconds' => $oldestPendingAgeSeconds,
        ];

        return $this;
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        if ($query === 'select 1' && $this->failPing) {
            throw new RuntimeException('connection to host=db.internal password=hunter2 failed');
        }
        if (str_contains((string) $query, 'integration.consumer_diagnostics_v1()')) {
            $this->queries[] = (string) $query;
            if ($this->failConsumerSqlState !== null || $this->consumerDeliveries === null) {
                $message = 'simulated error dsn=pgsql://user:hunter2@db.internal';
                $error = new PDOException($message);
                $error->errorInfo = [$this->failConsumerSqlState ?? '42883', 0, $message];

                throw new QueryException($this->getName(), $query, $bindings, $error);
            }

            return $this->consumerDeliveries;
        }
        foreach (['carrier_outbox' => $this->outbox, 'carrier_inbox' => $this->inbox] as $table => $row) {
            if (str_contains((string) $query, 'from '.$table)) {
                $this->queries[] = (string) $query;
                if ($this->failMetrics) {
                    throw new RuntimeException('relation "'.$table.'" is broken dsn=pgsql://user:hunter2@db.internal');
                }

                return $row;
            }
        }

        return parent::selectOne($query, $bindings, $useReadPdo);
    }
}
