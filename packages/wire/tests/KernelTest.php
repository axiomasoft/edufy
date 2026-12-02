<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Edufy\Wire\WireConfigurationError;
use Edufy\Wire\WireException;
use InvalidArgumentException;
use RuntimeException;

final class KernelTest extends WireTestCase
{
    private const SECRET = 'k3rnel-test-credential-0123456789abcdef-current';

    private const PREVIOUS = 'k3rnel-test-credential-0123456789abcdef-previous';

    private int $calls = 0;

    /** @var list<string> */
    private array $reports = [];

    private function kernel(?callable $handler = null, string $bind = 'commerce.reservations.reserve', ?callable $authorize = null, bool $guarded = true, ?InMemoryIdempotencyRegistry $registry = null): WireKernel
    {
        $catalog = self::catalog();
        $creds = new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve', 'commerce.reservations.status', 'commerce.reservations.release']],
            ['caller' => 'ai', 'sha256' => hash('sha256', self::PREVIOUS), 'slot' => 'previous', 'operations' => ['commerce.reservations.reserve']],
        ], production: true);
        $handlers = new HandlerRegistry($catalog, 'commerce');
        $handlers->bind($bind, $handler ?? function (OperationRequest $r): HandlerResult {
            $this->calls++;

            return new HandlerResult(['result' => ['reservation_id' => self::uuid(77), 'lease_expires_at' => '2026-10-09T00:10:00Z']], revision: 1);
        }, $guarded ? ($authorize ?? static fn (): string => 'actor:'.self::uuid(30)) : null);

        return new WireKernel($catalog, 'commerce', $creds, $handlers, $registry ?? new InMemoryIdempotencyRegistry, function (string $e, array $ctx): void {
            $this->reports[] = $e.' '.json_encode($ctx);
        });
    }

    /** @return array<string, mixed> */
    private function envelope(int $op = 1, int $amount = 1000): array
    {
        return ['operation_id' => self::uuid($op), 'correlation_id' => self::uuid(900), 'causation_id' => null, 'actor_credential' => 'opaque-actor-secret',
            'scope' => ['type' => 'school', 'owner' => 'commerce', 'id' => self::uuid(5), 'purpose' => 'ai.run'], 'expected_revision' => null, 'reason' => null,
            'payload' => ['account_ref' => 'acct-1', 'amount' => ['minor_units' => $amount, 'unit' => 'XCR'], 'purpose' => 'ai.run', 'lease_seconds' => 600]];
    }

    private function post(WireKernel $k, array $env, string $secret = self::SECRET, string $path = '/internal/v1/reservations/reserve'): WireResponse
    {
        return $k->handle('POST', $path, ['authorization' => 'Bearer '.$secret], (string) json_encode($env));
    }

    public function test_success_replay_and_idempotency_conflict(): void
    {
        $registry = new InMemoryIdempotencyRegistry;
        $k = $this->kernel(registry: $registry);
        $first = $this->post($k, $this->envelope());
        self::assertSame(200, $first->status);
        self::assertSame('done', $first->body['status']);
        self::assertMatchesRegularExpression('/^jcs-sha256-v1:[0-9a-f]{64}$/D', $registry->find('ai', self::uuid(1))->inputHash);
        $replay = $this->post($k, ['correlation_id' => self::uuid(901), 'actor_credential' => 'another-short-lived'] + $this->envelope());
        self::assertSame(200, $replay->status);
        self::assertSame('true', $replay->headers['Edufy-Idempotent-Replay'] ?? null);
        self::assertSame($first->body, $replay->body);
        self::assertSame(1, $this->calls, 'replay does not re-run the effect');
        $conflict = $this->post($k, $this->envelope(1, 2000));
        self::assertSame([409, 'idempotency_conflict', 'not_applied'], [$conflict->status, $conflict->body['code'], $conflict->body['outcome']]);
        self::assertSame(1, $this->calls);
    }

    public function test_a_retained_legacy_outcome_replays_without_rewriting_or_repeating_the_effect(): void
    {
        $registry = new InMemoryIdempotencyRegistry;
        $kernel = $this->kernel(registry: $registry);
        $hash = WireKernel::inputHash(self::catalog()->operation('commerce.reservations.reserve'), $this->envelope());
        $stored = new StoredOutcome($hash, 200, ['revision' => 42], 'actor:'.self::uuid(30));
        $registry->remember('ai', self::uuid(1), $stored, 30);

        $reply = $this->post($kernel, $this->envelope());
        self::assertSame(200, $reply->status);
        self::assertSame('true', $reply->headers['Edufy-Idempotent-Replay']);
        self::assertSame($stored->body, $reply->body);
        $conflict = $this->post($kernel, $this->envelope(amount: 1001));
        self::assertSame([409, 'idempotency_conflict'], [$conflict->status, $conflict->body['code']]);
        self::assertSame(0, $this->calls);
        self::assertSame($stored, $registry->find('ai', self::uuid(1)));
    }

    public function test_duplicate_members_are_refused_before_the_handler(): void
    {
        $kernel = $this->kernel();
        $body = json_encode($this->envelope(), JSON_THROW_ON_ERROR);
        foreach (['"unit"', '"\u0075nit"'] as $key) {
            $duplicate = str_replace('"unit":', $key.':"wrong","unit":', $body);
            $reply = $kernel->handle('POST', '/internal/v1/reservations/reserve', ['authorization' => 'Bearer '.self::SECRET], $duplicate);
            self::assertSame([422, 'invalid'], [$reply->status, $reply->body['code']]);
            self::assertSame([['pointer' => '/payload/amount/unit', 'reason' => 'json.duplicate_key']], $reply->body['details']);
            self::assertSame(self::uuid(1), $reply->body['operation_id']);
            self::assertSame(self::uuid(900), $reply->body['correlation_id']);
        }
        self::assertSame(0, $this->calls);
    }

    public function test_previous_rotation_slot_is_accepted_and_unknown_or_short_credentials_are_refused(): void
    {
        $k = $this->kernel();
        self::assertSame(200, $this->post($k, $this->envelope(2), self::PREVIOUS)->status);
        self::assertSame(401, $this->post($k, $this->envelope(3), 'k3rnel-test-credential-0123456789abcdef-revoked')->status);
        self::assertSame(401, $this->post($k, $this->envelope(3), 'short')->status);
        self::assertSame(401, $k->handle('POST', '/internal/v1/reservations/reserve', [], (string) json_encode($this->envelope(3)))->status);
    }

    public function test_replay_rechecks_current_authority_with_a_refreshed_credential_without_repeating_effect(): void
    {
        $allowed = true;
        $observations = 0;
        $k = $this->kernel(authorize: static function () use (&$allowed, &$observations): string {
            $observations++;
            if (! $allowed) {
                throw new WireException(ErrorCode::Forbidden);
            }

            return 'actor:'.self::uuid(30);
        });
        $first = $this->post($k, $this->envelope());
        self::assertSame(200, $first->status);
        $refreshed = ['actor_credential' => 'refreshed-credential'] + $this->envelope();
        self::assertSame($first->body, $this->post($k, $refreshed)->body);
        $allowed = false;
        $denied = $this->post($k, $refreshed);
        self::assertSame([403, 'forbidden'], [$denied->status, $denied->body['code']]);
        self::assertArrayNotHasKey('data', $denied->body);
        $allowed = true;
        self::assertSame($first->body, $this->post($k, $refreshed)->body, 'denial must not replace the retained success');
        self::assertSame(4, $observations);
        self::assertSame(1, $this->calls);
    }

    public function test_another_currently_authorized_actor_cannot_adopt_a_stored_command(): void
    {
        $actor = self::uuid(30);
        $k = $this->kernel(authorize: static function () use (&$actor): string {
            return 'actor:'.$actor;
        });
        $first = $this->post($k, $this->envelope());
        self::assertSame(200, $first->status);
        $actor = self::uuid(31);
        $denied = $this->post($k, $this->envelope());
        self::assertSame([403, 'forbidden'], [$denied->status, $denied->body['code']]);
        self::assertArrayNotHasKey('data', $denied->body);
        $actor = self::uuid(30);
        self::assertSame($first->body, $this->post($k, $this->envelope())->body);
        self::assertSame(1, $this->calls);
    }

    public function test_owner_authorization_outage_does_not_return_or_replace_a_stored_outcome(): void
    {
        $available = true;
        $k = $this->kernel(authorize: static function () use (&$available): string {
            if (! $available) {
                throw new WireException(ErrorCode::Unavailable);
            }

            return 'actor:'.self::uuid(30);
        });
        $first = $this->post($k, $this->envelope());
        self::assertSame(200, $first->status);
        $available = false;
        $denied = $this->post($k, $this->envelope());
        self::assertSame(503, $denied->status);
        self::assertArrayNotHasKey('data', $denied->body);
        $available = true;
        self::assertSame($first->body, $this->post($k, $this->envelope())->body);
        self::assertSame(1, $this->calls);
    }

    public function test_a_command_without_explicit_owner_result_authorization_cannot_execute(): void
    {
        $denied = $this->post($this->kernel(guarded: false), $this->envelope());
        self::assertSame([501, 'not_implemented'], [$denied->status, $denied->body['code']]);
        self::assertSame(0, $this->calls);
    }

    public function test_allowlist_unknown_path_invalid_input_and_unbound_operation(): void
    {
        $k = $this->kernel();
        self::assertSame(403, $this->post($k, $this->envelope(4), self::PREVIOUS, '/internal/v1/reservations/status')->status, 'previous slot only allows reserve');
        self::assertSame(404, $this->post($k, $this->envelope(4), self::SECRET, '/internal/v1/Billing/CreditLedger')->status, 'no RPC by class/method');
        self::assertSame(404, $k->handle('GET', '/internal/v1/reservations/reserve', ['authorization' => 'Bearer '.self::SECRET], '')->status);
        $bad = $this->envelope(5);
        $bad['payload']['amount']['minor_units'] = '10.50';
        $r = $this->post($k, $bad);
        self::assertSame([422, 'invalid', 'not_applied'], [$r->status, $r->body['code'], $r->body['outcome']]);
        self::assertStringNotContainsString('10.50', $r->json());
        self::assertStringNotContainsString('opaque-actor-secret', $r->json());
        $unbound = $this->post($k, ['payload' => ['reservation_id' => self::uuid(6)]] + $this->envelope(6), self::SECRET, '/internal/v1/reservations/release');
        self::assertSame([501, 'not_implemented'], [$unbound->status, $unbound->body['code']]);
        self::assertSame(422, $k->handle('POST', '/internal/v1/reservations/reserve', ['authorization' => 'Bearer '.self::SECRET], '{not json')->status);
    }

    public function test_handler_errors_map_to_catalogued_codes_and_unknown_outcome(): void
    {
        $k = $this->kernel(static fn (): HandlerResult => throw new WireException(ErrorCode::StaleRevision, [['pointer' => '/expected_revision', 'reason' => 'stale']]));
        $r = $this->post($k, $this->envelope(7));
        self::assertSame([409, 'stale_revision', 'not_applied', false], [$r->status, $r->body['code'], $r->body['outcome'], $r->body['retryable']]);

        $k = $this->kernel(static fn (): HandlerResult => throw new RuntimeException('SQLSTATE secret detail'));
        $r = $this->post($k, $this->envelope(8));
        self::assertSame([503, 'unavailable', 'unknown', true], [$r->status, $r->body['code'], $r->body['outcome'], $r->body['retryable']]);
        self::assertStringNotContainsString('SQLSTATE', $r->json());
        self::assertStringNotContainsString('opaque-actor-secret', implode("\n", $this->reports));

        $k = $this->kernel(static fn (): HandlerResult => new HandlerResult(['result' => ['reservation_id' => 'not-a-uuid']]));
        $r = $this->post($k, $this->envelope(9));
        self::assertSame([503, 'unknown'], [$r->status, $r->body['outcome']], 'owner cannot answer outside its own response schema');
    }

    public function test_busy_handler_reply_is_retryable_and_never_retained(): void
    {
        $calls = 0;
        $kernel = $this->kernel(function () use (&$calls): never {
            $calls++;
            throw new WireException(ErrorCode::CommandInProgress);
        });
        foreach ([1, 2] as $attempt) {
            $response = $this->post($kernel, $this->envelope());
            self::assertSame(409, $response->status);
            self::assertSame(['code' => 'conflict', 'operation_id' => self::uuid(1),
                'correlation_id' => self::uuid(900), 'retryable' => true, 'outcome' => 'unknown', 'details' => [['reason' => 'command_in_progress']]], $response->body);
            self::assertSame(['Retry-After' => '1'], $response->headers);
            self::assertSame($attempt, $calls);
        }
    }

    public function test_postgres_contention_releases_registry_state_and_cannot_store_a_busy_response(): void
    {
        $acquired = 'f';
        $inside = false;
        $registry = new PostgresIdempotencyRegistry(
            query: static function (string $sql, array $bindings) use (&$acquired): array {
                self::assertSame('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS acquired', $sql);
                self::assertSame([hash('sha256', "files\0government\0".self::uuid(1))], $bindings);

                return [(object) ['acquired' => $acquired]];
            },
            inTransaction: static function () use (&$inside): bool {
                return $inside;
            },
            transaction: static function (callable $operation) use (&$inside): WireResponse {
                $inside = true;
                try {
                    return $operation();
                } finally {
                    $inside = false;
                }
            },
            table: 'wire_commands', owner: 'files', failFastOnContention: true,
        );
        try {
            $registry->runCommand('government', self::uuid(1), static fn () => self::fail('Contender entered the handler'));
            self::fail('Busy command accepted');
        } catch (WireException $error) {
            self::assertSame(ErrorCode::CommandInProgress, $error->error);
            self::assertSame(1, $error->retryAfterSeconds);
        }
        self::assertFalse($inside);
        $acquired = 't';
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A retryable response has no terminal outcome.');
        $registry->runCommand('government', self::uuid(1), static function () use ($registry): void {
            $registry->remember('government', self::uuid(1), new StoredOutcome('hash', 409,
                ['code' => 'conflict', 'retryable' => true], 'actor:owner'), 1);
        });
    }

    public function test_handlers_can_only_be_bound_to_declared_operations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new HandlerRegistry(self::catalog(), 'commerce'))->bind('commerce.Billing\\CreditLedger::append', static fn () => null);
    }

    public function test_owner_preparation_precedes_atomic_dispatch_and_local_revalidation_guards_replay(): void
    {
        $registry = new PhaseRegistry;
        $localBinding = 'actor:owner';
        $preparations = $observations = 0;
        $handlers = new HandlerRegistry(self::catalog(), 'commerce');
        $handlers->bind('commerce.reservations.reserve', function () use ($registry): HandlerResult {
            self::assertTrue($registry->active);
            $this->calls++;

            return new HandlerResult(['result' => ['reservation_id' => self::uuid(77), 'lease_expires_at' => '2026-10-09T00:10:00Z']]);
        }, function () use ($registry): string {
            self::assertFalse($registry->active, 'current remote authority must precede SQL');

            return 'actor:owner';
        }, function (OperationRequest $request, string $hash, string $binding) use ($registry, &$preparations): void {
            self::assertFalse($registry->active, 'owner admission/IO must precede the final SQL transaction');
            self::assertSame('actor:owner', $binding);
            $preparations++;
        }, function () use ($registry, &$localBinding): string {
            self::assertTrue($registry->active, 'local state must be rechecked under the final SQL transaction');

            return $localBinding;
        }, observeReplay: function () use ($registry, &$observations): void {
            self::assertFalse($registry->active);
            $observations++;
        });
        $kernel = new WireKernel(self::catalog(), 'commerce', new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve']],
        ], production: true), $handlers, $registry);
        $first = $this->post($kernel, $this->envelope());
        self::assertSame(200, $first->status);
        self::assertSame($first->body, $this->post($kernel, $this->envelope())->body);
        self::assertSame('idempotency_conflict', $this->post($kernel, $this->envelope(1, 999))->body['code']);
        self::assertSame([1, 1], [$preparations, $observations]);
        $localBinding = 'actor:changed-local-revision';
        self::assertSame(403, $this->post($kernel, $this->envelope())->status);
        self::assertSame([1, 2, 1], [$preparations, $observations, $this->calls]);
        try {
            $handlers->bind('commerce.reservations.reserve', static fn () => throw new RuntimeException, static fn () => 'actor:owner');
            self::fail('Duplicate bind was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('commerce.reservations.reserve is already bound on commerce', $e->getMessage());
        }
        self::assertSame(403, $this->post($kernel, $this->envelope())->status);
    }

    public function test_receipt_committed_after_the_initial_lookup_is_replayed_under_lock(): void
    {
        $catalog = self::catalog();
        $registry = new PhaseRegistry;
        $handlers = new HandlerRegistry($catalog, 'commerce');
        $prepared = 0;
        $handlers->bind('commerce.reservations.reserve', static fn () => self::fail('Concurrent winner ran twice'),
            static function (OperationRequest $request) use ($registry): string {
                self::assertNull(WireKernel::initialOutcome($registry, $request));

                // Another transaction commits after owner authorization has read the initial snapshot.
                $body = ['operation_id' => $request->operationId, 'status' => 'done', 'revision' => 2, 'data' => (object) []];
                $hash = WireKernel::inputHash($request->operation, ['scope' => $request->scope, 'payload' => $request->payload,
                    'expected_revision' => $request->expectedRevision]);
                $registry->runCommand('ai', $request->operationId, static function () use ($registry, $request, $hash, $body): WireResponse {
                    $registry->remember('ai', $request->operationId, new StoredOutcome($hash, 200, $body, 'service:ai'), 30);

                    return new WireResponse(200, $body);
                });

                return 'service:ai';
            }, prepare: static function () use (&$prepared): void {
                $prepared++;
            });
        $kernel = new WireKernel($catalog, 'commerce', new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve']],
        ], production: true), $handlers, $registry);
        $reply = $this->post($kernel, $this->envelope());
        self::assertSame(1, $prepared);
        self::assertSame(200, $reply->status);
        self::assertSame('true', $reply->headers['Edufy-Idempotent-Replay'] ?? null);
        self::assertSame(2, $reply->body['revision']);
    }

    public function test_rejected_duplicate_bind_preserves_all_original_callbacks(): void
    {
        $catalog = self::catalog();
        $handlers = new HandlerRegistry($catalog, 'commerce');
        $callbacks = [];
        $handlers->bind('commerce.reservations.reserve', static function () use (&$callbacks): HandlerResult {
            $callbacks[] = 'handler';

            return new HandlerResult(['result' => ['reservation_id' => self::uuid(77), 'lease_expires_at' => '2026-10-09T00:10:00Z']]);
        }, static function () use (&$callbacks): string {
            $callbacks[] = 'authorize';

            return 'actor:owner';
        }, static function () use (&$callbacks): void {
            $callbacks[] = 'prepare';
        }, static function () use (&$callbacks): string {
            $callbacks[] = 'revalidate';

            return 'actor:owner';
        });

        $replacement = static fn () => throw new RuntimeException('Duplicate callback ran.');
        try {
            $handlers->bind('commerce.reservations.reserve', $replacement, $replacement, $replacement, $replacement);
            self::fail('Duplicate bind was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('commerce.reservations.reserve is already bound on commerce', $e->getMessage());
        }

        $kernel = new WireKernel($catalog, 'commerce', new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve', 'commerce.reservations.release']],
        ], production: true), $handlers, new InMemoryIdempotencyRegistry);
        self::assertSame(200, $this->post($kernel, $this->envelope())->status);
        self::assertSame(['authorize', 'prepare', 'revalidate', 'handler'], $callbacks);

        self::assertNull($handlers->handler('commerce.reservations.release'));
        $unbound = $this->post($kernel, ['payload' => ['reservation_id' => self::uuid(6)]] + $this->envelope(6), self::SECRET, '/internal/v1/reservations/release');
        self::assertSame([501, 'not_implemented'], [$unbound->status, $unbound->body['code']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('commerce.reservations.unknown is not declared by commerce');
        $handlers->bind('commerce.reservations.unknown', $replacement);
    }

    public function test_refused_preparation_does_not_poison_an_admitted_operation_with_a_terminal_outcome(): void
    {
        $registry = new PhaseRegistry;
        $handlers = new HandlerRegistry(self::catalog(), 'commerce');
        $handlers->bind('commerce.reservations.reserve', static fn () => throw new RuntimeException,
            static fn () => 'actor:owner', static fn () => throw new WireException(ErrorCode::IdempotencyConflict));
        $kernel = new WireKernel(self::catalog(), 'commerce', new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve']],
        ], production: true), $handlers, $registry);
        self::assertSame(409, $this->post($kernel, $this->envelope())->status);
        self::assertNull($registry->find('ai', self::uuid(1)));
        self::assertFalse($registry->active);
    }

    public function test_credential_store_refuses_plaintext_and_testing_entries_in_production(): void
    {
        try {
            new CredentialStore('commerce', [['caller' => 'ai', 'sha256' => self::SECRET, 'operations' => []]], production: false);
            self::fail('plaintext accepted');
        } catch (WireConfigurationError $e) {
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
        $this->expectException(WireConfigurationError::class);
        new CredentialStore('commerce', [['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => [], 'testing' => true]], production: true);
    }
}

/** Phase-order double only; real PostgreSQL rollback/custody is covered by owner runtime tests. */
final class PhaseRegistry implements AtomicIdempotencyRegistry
{
    public bool $active = false;

    private array $outcomes = [];

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        $this->active = true;
        try {
            return $operation();
        } finally {
            $this->active = false;
        }
    }

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->outcomes[$caller.$operationId] ?? null;
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        self::assertActive($this->active);
        $this->outcomes[$caller.$operationId] = $outcome;
    }

    private static function assertActive(bool $active): void
    {
        if (! $active) {
            throw new RuntimeException('Outcome stored outside the atomic phase.');
        }
    }
}
