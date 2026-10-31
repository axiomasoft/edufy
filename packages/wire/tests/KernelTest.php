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

    private function kernel(?callable $handler = null, string $bind = 'commerce.reservations.reserve', ?callable $authorize = null, bool $guarded = true, ?callable $reporter = null): WireKernel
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

        return new WireKernel($catalog, 'commerce', $creds, $handlers, new InMemoryIdempotencyRegistry, $reporter ?? function (string $e, array $ctx): void {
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
        $k = $this->kernel();
        $first = $this->post($k, $this->envelope());
        self::assertSame(200, $first->status);
        self::assertSame('done', $first->body['status']);
        $replay = $this->post($k, ['correlation_id' => self::uuid(901), 'actor_credential' => 'another-short-lived'] + $this->envelope());
        self::assertSame(200, $replay->status);
        self::assertSame('true', $replay->headers['Edufy-Idempotent-Replay'] ?? null);
        self::assertSame($first->body, $replay->body);
        self::assertSame(1, $this->calls, 'replay does not re-run the effect');
        $conflict = $this->post($k, $this->envelope(1, 2000));
        self::assertSame([409, 'idempotency_conflict', 'not_applied'], [$conflict->status, $conflict->body['code'], $conflict->body['outcome']]);
        self::assertSame(1, $this->calls);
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

    public function test_handlers_can_only_be_bound_to_declared_operations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new HandlerRegistry(self::catalog(), 'commerce'))->bind('commerce.Billing\\CreditLedger::append', static fn () => null);
    }

    public function test_failure_context_only_exposes_typed_five_character_sqlstate_and_never_exception_details(): void
    {
        $message = 'exception-message-sentinel '.self::SECRET.' opaque-actor-secret acct-1';
        $pdo = new \PDOException($message);
        $pdo->errorInfo = ['55P03', 123, 'driver-detail-sentinel'];
        $invalid = new \PDOException($message, 55003);
        $invalid->errorInfo = ["55P03\ncredential-sentinel", 123, $message];
        $spoofed = new class($message) extends RuntimeException
        {
            public array $errorInfo = ['55P03'];
        };
        foreach ([[$pdo, '55P03'], [new RuntimeException($message, 55003, $pdo), '55P03'],
            [$invalid, null], [new RuntimeException($message, 55003), null], [$spoofed, null]] as [$error, $sqlstate]) {
            foreach ([false, true] as $authorization) {
                $this->reports = [];
                $calls = 0;
                $fail = static function () use ($error, &$calls): never {
                    $calls++;
                    throw $error;
                };
                $kernel = $authorization ? $this->kernel(authorize: $fail) : $this->kernel($fail);
                $response = $this->post($kernel, $this->envelope());
                self::assertSame(503, $response->status);
                self::assertSame(['code' => 'unavailable', 'operation_id' => self::uuid(1), 'correlation_id' => self::uuid(900),
                    'retryable' => true, 'outcome' => 'unknown', 'details' => []], $response->body);
                self::assertSame(1, $calls, 'failure diagnostics must never retry');
                $class = $error === $spoofed ? null : $error::class;
                self::assertSame(['wire.handler_failed '.json_encode(['operation' => 'commerce.reservations.reserve', 'caller' => 'ai',
                    'operation_id' => self::uuid(1), 'failure' => 'unexpected_exception', 'exception' => $class, 'sqlstate' => $sqlstate])], $this->reports);
                foreach ([self::SECRET, 'opaque-actor-secret', 'acct-1', 'exception-message-sentinel', 'driver-detail-sentinel', 'credential-sentinel'] as $secret) {
                    self::assertFalse(str_contains($response->json().implode("\n", $this->reports), $secret), 'Failure details escaped the fixed allowlist.');
                }
            }
        }
        $this->reports = [];
        $bad = ['operation_id' => 'invalid-id-credential-sentinel'] + $this->envelope();
        self::assertSame(422, $this->post($this->kernel(), $bad)->status);
        self::assertSame([], $this->reports, 'invalid operation IDs cannot reach failure diagnostics');
    }

    public function test_handled_503_and_response_contract_failures_have_distinct_safe_markers(): void
    {
        foreach ([false, true] as $authorization) {
            $this->reports = [];
            $fail = static fn () => throw new WireException(ErrorCode::Unavailable);
            $response = $this->post($authorization ? $this->kernel(authorize: $fail) : $this->kernel($fail), $this->envelope());
            self::assertSame([503, 'unavailable', 'not_applied', true], [$response->status, $response->body['code'], $response->body['outcome'], $response->body['retryable']]);
            self::assertSame(['wire.handler_failed '.json_encode(['operation' => 'commerce.reservations.reserve',
                'operation_id' => self::uuid(1), 'failure' => 'wire_503', 'code' => 'unavailable', 'outcome' => 'not_applied'])], $this->reports);
        }
        $this->reports = [];
        $response = $this->post($this->kernel(static fn () => new HandlerResult(['result' => ['reservation_id' => self::SECRET]])), $this->envelope());
        self::assertSame([503, 'unavailable', 'unknown'], [$response->status, $response->body['code'], $response->body['outcome']]);
        self::assertSame(['wire.response_contract_violation '.json_encode(['operation' => 'commerce.reservations.reserve',
            'operation_id' => self::uuid(1), 'failure' => 'response_contract_violation'])], $this->reports);
        self::assertStringNotContainsString(self::SECRET, $response->json().implode("\n", $this->reports));
    }

    public function test_a_throwing_reporter_cannot_change_failure_mapping_or_duplicate_handler_calls(): void
    {
        $reporter = static fn () => throw new RuntimeException('reporter-secret-sentinel');
        foreach (['exception', 'wire', 'contract'] as $failure) {
            $calls = 0;
            $kernel = $this->kernel(static function () use ($failure, &$calls): HandlerResult {
                $calls++;

                return match ($failure) {
                    'exception' => throw new RuntimeException('handler-secret-sentinel'),
                    'wire' => throw new WireException(ErrorCode::Unavailable),
                    'contract' => new HandlerResult(['result' => ['reservation_id' => 'body-secret-sentinel']]),
                };
            }, reporter: $reporter);
            $response = $this->post($kernel, $this->envelope());
            self::assertSame([503, 'unavailable', $failure === 'wire' ? 'not_applied' : 'unknown', true],
                [$response->status, $response->body['code'], $response->body['outcome'], $response->body['retryable']]);
            self::assertSame(1, $calls);
            self::assertStringNotContainsString('secret-sentinel', $response->json());
        }
    }

    public function test_owner_preparation_precedes_atomic_dispatch_and_local_revalidation_guards_replay(): void
    {
        $registry = new PhaseRegistry;
        $localBinding = 'actor:owner';
        $remoteCalls = 0;
        $admitted = [];
        $handlers = new HandlerRegistry(self::catalog(), 'commerce');
        $handlers->bind('commerce.reservations.reserve', function () use ($registry): HandlerResult {
            self::assertTrue($registry->active);
            $this->calls++;

            return new HandlerResult(['result' => ['reservation_id' => self::uuid(77), 'lease_expires_at' => '2026-10-09T00:10:00Z']]);
        }, function () use ($registry): string {
            self::assertFalse($registry->active, 'current remote authority must precede SQL');

            return 'actor:owner';
        }, function (OperationRequest $request, string $hash, string $binding) use ($registry, &$remoteCalls, &$admitted): void {
            self::assertFalse($registry->active, 'owner admission/IO must precede the final SQL transaction');
            self::assertSame('actor:owner', $binding);
            if (isset($admitted[$request->operationId]) && $admitted[$request->operationId] !== $hash) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
            $admitted[$request->operationId] = $hash;
            if ($registry->find($request->caller->service, $request->operationId) === null) {
                $remoteCalls++;
            }
        }, function () use ($registry, &$localBinding): string {
            self::assertTrue($registry->active, 'local state must be rechecked under the final SQL transaction');

            return $localBinding;
        });
        $kernel = new WireKernel(self::catalog(), 'commerce', new CredentialStore('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', self::SECRET), 'operations' => ['commerce.reservations.reserve']],
        ], production: true), $handlers, $registry);
        $first = $this->post($kernel, $this->envelope());
        self::assertSame(200, $first->status);
        self::assertSame($first->body, $this->post($kernel, $this->envelope())->body);
        self::assertSame('idempotency_conflict', $this->post($kernel, $this->envelope(1, 999))->body['code']);
        $localBinding = 'actor:changed-local-revision';
        self::assertSame(403, $this->post($kernel, $this->envelope())->status);
        self::assertSame([1, 1], [$remoteCalls, $this->calls]);
        // Rebinding an existing handler clears its old preparation and local guard.
        $handlers->bind('commerce.reservations.reserve', static fn () => throw new RuntimeException, static fn () => 'actor:owner');
        self::assertSame($first->body, $this->post($kernel, $this->envelope())->body);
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
