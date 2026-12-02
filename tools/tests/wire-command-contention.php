<?php

declare(strict_types=1);

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;

$root = dirname(__DIR__, 2);
$loader = require $root.'/tools/vendor/autoload.php';
$loader->addPsr4('Edufy\\Wire\\', $root.'/packages/wire/src', true);

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

// Uses libpq's PGHOST, PGPORT, PGUSER and PGPASSWORD or the suite's DB_* settings.
// Only the contender owns a temporary receipt table. No service tables are touched.
$dsn = 'pgsql:dbname='.(getenv('PGDATABASE') ?: getenv('DB_DATABASE') ?: 'postgres');
foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT'] as $name => $variable) {
    if (getenv($variable)) {
        $dsn .= ';'.$name.'='.getenv($variable);
    }
}
$connect = static fn (): PDO => new PDO($dsn, getenv('DB_USERNAME') ?: null, getenv('DB_PASSWORD') ?: null);
$holder = $connect();
$db = $connect();
$db->exec("SET lock_timeout = '1s'");
$db->exec('CREATE TEMP TABLE wire_commands (
    caller_service text NOT NULL, operation_id uuid NOT NULL, input_hash text NOT NULL, authorization_binding text NOT NULL,
    http_status integer NOT NULL, response_body jsonb NOT NULL, retain_until timestamptz NOT NULL, created_at timestamptz NOT NULL,
    PRIMARY KEY (caller_service, operation_id))');
$rows = static fn (): int => (int) $db->query('SELECT count(*) FROM wire_commands')->fetchColumn();
$registry = new PostgresIdempotencyRegistry(
    query: static function (string $sql, array $bindings) use ($db): array {
        $statement = $db->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_OBJ);
    },
    inTransaction: $db->inTransaction(...),
    transaction: static function (callable $operation) use ($db): WireResponse {
        $db->beginTransaction();
        try {
            $response = $operation();
            $db->commit();

            return $response;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    },
    table: 'wire_commands', owner: 'commerce',
);
$catalog = new ContractCatalog($root.'/contracts');
$op = $catalog->operation('commerce.reservations.reserve');
$envelope = clone $op->examples['request'];
$envelope->operation_id = CallContext::uuid();
$body = json_encode($envelope, JSON_THROW_ON_ERROR);
$handlers = new HandlerRegistry($catalog, 'commerce');
$preparations = $observations = $effects = 0;
$handlers->bind($op->id, static function () use ($db, $op, &$effects): HandlerResult {
    check($db->inTransaction(), 'Handler outside the command transaction');
    $effects++;

    return new HandlerResult((array) $op->examples['response']->data);
}, static fn (): string => 'service:ai',
    prepare: static function () use ($db, &$preparations): void {
        check(! $db->inTransaction(), 'Preparation inside the command transaction');
        $preparations++;
    },
    observeReplay: static function () use ($db, &$observations): void {
        check(! $db->inTransaction(), 'Replay observation inside the command transaction');
        $observations++;
    },
);
$token = bin2hex(random_bytes(24));
$credentials = new CredentialStore('commerce', [
    ['caller' => 'ai', 'sha256' => hash('sha256', $token), 'operations' => [$op->id]],
], production: false);
$kernel = new WireKernel($catalog, 'commerce', $credentials, $handlers, $registry);
$post = static fn (): WireResponse => $kernel->handle('POST', $op->path, ['authorization' => 'Bearer '.$token], $body);

$holder->beginTransaction();
$lock = $holder->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))');
$lock->execute([hash('sha256', "commerce\0ai\0".$envelope->operation_id)]);
unset($lock);
putenv('WIRE_IDEMPOTENCY_FAIL_FAST=0');
try {
    $registry->runCommand('ai', $envelope->operation_id, static fn () => throw new RuntimeException('Entered a held lock'));
    throw new RuntimeException('Blocking rollout guard did not wait');
} catch (PDOException $error) {
    check($error->getCode() === '55P03', 'Expected PostgreSQL lock_timeout with rollout guard disabled');
}
putenv('WIRE_IDEMPOTENCY_FAIL_FAST');

$start = hrtime(true);
$busy = $post();
$elapsed = (hrtime(true) - $start) / 1_000_000;
check($elapsed < 250, "Contender took {$elapsed} ms");
check($busy->status === 409 && $busy->body === [
    'code' => 'conflict', 'operation_id' => $envelope->operation_id, 'correlation_id' => $envelope->correlation_id,
    'retryable' => true, 'outcome' => 'unknown', 'details' => [['reason' => 'command_in_progress']],
] && $busy->headers === ['Retry-After' => '1'], 'Unexpected contention response');
check($rows() === 0 && $effects === 0 && ! $db->inTransaction(), 'Busy attempt left effects or an open transaction');

// Closing the independent session abandons its transaction and releases the fence.
$holder = null;
$beforeRecovery = $preparations;
$first = $post();
check($first->status === 200 && $rows() === 1 && $effects === 1, 'Command did not recover after session loss');
$replay = $post();
check($replay->status === 200 && $replay->body == $first->body
    && ($replay->headers['Edufy-Idempotent-Replay'] ?? null) === 'true', 'Expected the retained reply');
check($preparations === $beforeRecovery + 1 && $observations === 1 && $effects === 1 && $rows() === 1,
    'Replay repeated preparation, handler or receipt');
printf("PASS: contention %.2f ms, blocking rollout guard, session loss, one effect and one replay observation\n", $elapsed);
