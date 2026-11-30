<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Application\Reservations\SettleReservation;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\ControLLM\Ed25519SnapshotVerifier;
use Billing\Infrastructure\ControLLM\ProviderReceiptProofVerifier;
use Billing\Tests\Support\BillingPolicy;
use ControLLM\Contracts\Math\CanonicalJson;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/MultiLevelQuotaDelegationAndSpilloverTest.php';

final class ReservationWireV1CompatAndDispatchFenceTest extends ServiceTestCase
{
    private function vectors(): array
    {
        return json_decode(file_get_contents(dirname(base_path(), 2).'/plan/packs-int/examples/contracts/commerce_reservations_v2.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_nine_operations_accept_every_wire_vector_and_reject_noncanonical_amounts(): void
    {
        $operations = $this->vectors()['operations'];
        self::assertCount(9, $operations);
        $validator = new SchemaValidator(dirname(base_path(), 2).'/contracts');
        foreach ($operations as $op) {
            foreach ($op['examples'] as $name => $example) {
                $schema = str_contains($name, 'request') ? $op['request'] : $op['responses']['200'];
                self::assertSame([], $validator->validate($example, SchemaValidator::BASE.'commerce/http/v1/'.$schema), $op['id'].' '.$name);
            }
        }
        $reserve = $operations[1]['examples']['request'];
        $reserve['payload']['amount']['minor_units'] = '060';
        self::assertNotEmpty($validator->validate($reserve, SchemaValidator::BASE.'commerce/http/v1/'.$operations[1]['request']));
    }

    public function test_trusted_ed25519_vector_and_rehashed_forgery(): void
    {
        $vectors = $this->vectors();
        $signed = $vectors['operations'][1]['examples']['request']['payload']['rate_card_snapshot_signed'];
        $key = $vectors['test_verification_keys'][$signed['issuer_key_id']]['public_key_base64'];
        $verify = static fn ($envelope) => (new Ed25519SnapshotVerifier)->verify($envelope, ['gpt-4.1-mini'],
            [$signed['issuer_id'] => [$signed['issuer_key_id'] => $key]], new DateTimeImmutable('2026-06-01T00:00:00Z'));
        $card = $verify($signed);
        self::assertSame('gpt-4.1-mini', $card['entry']['model']);
        $card['entry']['input_per_million_micros'] = 0;
        $signed['canonical_snapshot_json'] = CanonicalJson::encode($card);
        $signed['snapshot_sha256'] = hash('sha256', $signed['canonical_snapshot_json']);
        $this->expectException(WireException::class);
        $verify($signed);
    }

    public function test_a_receipt_hash_does_not_authorize_a_different_dispatch_fence(): void
    {
        $vector = $this->vectors()['operations'][5]['examples']['request']['payload'];
        $key = sodium_crypto_sign_keypair();
        $this->setPublicKey(sodium_crypto_sign_publickey($key));
        $proof = $vector['provider_receipt_proof'];
        $attempt = $proof['provider_attempt_id'];
        $id = $vector['reservation_id'];
        $breakdown = $vector['confirmed_breakdown'];
        $proof['usage_digest'] = CanonicalJson::sha256($breakdown);
        $proof['attestation_signature'] = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode([
            'controllm.provider_receipt.v1', $proof['provider_receipt_ref'], $proof['raw_receipt_sha256'],
            $proof['usage_digest'], $attempt, $id, 2,
        ]), sodium_crypto_sign_secretkey($key)));
        $verifier = new ProviderReceiptProofVerifier;
        $verifier->verify($proof, $attempt, $id, 2, $breakdown);
        $this->expectException(WireException::class);
        $verifier->verify($proof, $attempt, $id, 3, $breakdown);
    }

    private function setPublicKey(string $key): void
    {
        $name = 'CONTROLLM_RECEIPT_PUBLIC_CREDENTIAL';
        $previous = $_ENV[$name] ?? null;
        $_ENV[$name] = base64_encode($key);
        $this->beforeApplicationDestroyed(static function () use ($previous, $name) {
            if ($previous === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $previous;
            }
        });
    }

    public function test_a_legacy_hold_created_after_backfill_can_settle_with_its_original_owner(): void
    {
        BillingPolicy::forPlatform();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () {
            $account = CreditAccount::factory()->create(['balance' => '10.0000']);
            foreach (['release', 'capture'] as $transition) {
                $id = (string) Str::uuid7();
                DB::table('bil_reservations')->insert(['id' => $id, 'caller' => 'ai', 'account_ref' => $account->id,
                    'operation_id' => (string) Str::uuid7(), 'request_hash' => hash('sha256', $id), 'purpose' => 'ai.run',
                    'currency' => 'XCR', 'state' => 'reserved', 'amount_minor' => 100, 'lease_until' => now()->addMinutes(5), 'revision' => 1]);
                $settle = app(SettleReservation::class);
                $state = $transition === 'capture' ? $settle->capture('ai', $id, 100)->state : $settle->release('ai', $id)->state;
                self::assertSame($transition === 'capture' ? 'captured' : 'released', $state);
                self::assertDatabaseHas('bil_reservation_routing', ['reservation_id' => $id, 'financial_owner' => 'legacy', 'state' => $state]);
            }
        });
    }

    public function test_a_lost_dispatch_reply_is_replayed_and_a_new_operation_with_a_stale_fence_is_refused(): void
    {
        $f = new DelegationFixture;
        $pool = $f->ministry('1000');
        $school = $f->owner->school;
        $f->edge($f->root, 'school:'.$school, '1000');
        $f->useSchool($school);
        $held = $f->ok($f->reserve('100'));
        $account = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create([
            'holder_type' => 'org_schools', 'holder_id' => $school,
        ]));
        $vectors = array_column($this->vectors()['operations'], null, 'id');
        $pricing = $vectors['commerce.reservations.reserve_v2']['examples']['request']['payload']['rate_card_snapshot_signed'];
        $card = json_decode($pricing['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $card['entry']['input_per_million_micros'] = 1000000;
        $card['credit_policy']['markup_bps'] = 0;
        DB::table('bil_reservation_routing')->insert(['reservation_id' => $held['id'], 'account_id' => $account->id, 'caller_service' => 'ai',
            'canonical_version' => 'v2', 'financial_owner' => 'tariffler', 'service_context' => 'school_lesson', 'feature_key' => 'ai.credits',
            'actor_ref' => 'user:'.$f->owner->actor, 'beneficiary_ref' => 'school:'.$school, 'state' => 'held', 'external_reserve_key' => $held['id'],
            'rate_card_json' => CanonicalJson::encode($card), 'canonical_request_hash' => hash('sha256', $held['id']), 'lease_expires_at' => now()->addMinutes(5), 'reserved_credits_minor' => '100']);
        $token = 'commerce-wire-dispatch-test-credential';
        $op = $this->vectors()['operations'][2];
        config(['commerce.wire.credentials' => [['caller' => 'ai', 'sha256' => hash('sha256', $token), 'testing' => true, 'operations' => array_keys($vectors)]]]);
        app()->forgetInstance(WireKernel::class);
        $call = static fn ($body, $path = null) => app(WireKernel::class)->handle('POST', $path ?? $op['path'], ['authorization' => 'Bearer '.$token], json_encode($body, JSON_THROW_ON_ERROR));
        $request = $op['examples']['request'];
        $request['operation_id'] = (string) Str::uuid7();
        $request['payload']['reservation_id'] = $held['id'];
        foreach (array_keys(DB::getConnections()) as $connection) {
            DB::purge($connection);
        }
        [$parent, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            fclose($parent);
            try {
                $first = $call($request);
                // The owner has committed. The first consumer loses the complete HTTP reply.
                $fresh = $first->status === 200 && $first->body['data']->result['dispatch_authorized'] === true;
                fwrite($worker, $fresh ? 'C' : 'F');
                fclose($worker);
                exit($fresh ? 0 : 1);
            } catch (\Throwable) {
                exit(1);
            }
        }
        fclose($worker);
        stream_set_timeout($parent, 30);
        try {
            self::assertSame('C', fread($parent, 1));
            $duplicate = $call($request);
            self::assertSame(200, $duplicate->status, $duplicate->json());
            self::assertSame('true', $duplicate->headers['Edufy-Idempotent-Replay']);
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }
        self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        $request['operation_id'] = (string) Str::uuid7();
        self::assertSame(409, $call($request)->status);
        self::assertDatabaseHas('bil_reservation_routing', ['reservation_id' => $held['id'], 'state' => 'dispatching', 'dispatch_fence' => 2]);

        $capture = $vectors['commerce.reservations.capture_v2'];
        $conservative = $capture['examples']['conservative_request'];
        $conservative['operation_id'] = (string) Str::uuid7();
        $conservative['payload']['reservation_id'] = $held['id'];
        $conservative['payload']['attempt'] = $request['payload']['attempt'];
        $conservative['payload']['external_capture_key'] = 'capture:'.$held['id'];
        $captured = $f->ok($call($conservative, $capture['path']));
        self::assertSame('settled_conservative', $captured['state']);
        self::assertSame('100', $captured['settled_credits_minor']);
        $before = $f->remaining($pool);
        $refund = $vectors['commerce.reservations.refund_v2'];
        $late = $refund['examples']['request'];
        $late['operation_id'] = (string) Str::uuid7();
        $payload = &$late['payload'];
        $payload['refund_key'] = 'refund:'.$held['id'];
        $payload['reservation_id'] = $held['id'];
        $payload['fact_id'] = $captured['fact_id'];
        $payload['predecessor_digest'] = $captured['usage_revision_digest'];
        $payload['confirmed_breakdown'] = array_fill_keys(array_keys($payload['confirmed_breakdown']), 0);
        $payload['confirmed_breakdown']['uncached_input_tokens'] = 6;
        $key = sodium_crypto_sign_keypair();
        $this->setPublicKey(sodium_crypto_sign_publickey($key));
        $proof = &$payload['provider_receipt_proof'];
        $proof['provider_attempt_id'] = $request['payload']['attempt'];
        $proof['usage_digest'] = CanonicalJson::sha256($payload['confirmed_breakdown']);
        $proof['raw_receipt_sha256'] = hash('sha256', CanonicalJson::encode($payload['confirmed_breakdown']));
        $proof['attestation_signature'] = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode([
            'controllm.provider_receipt.v1', $proof['provider_receipt_ref'], $proof['raw_receipt_sha256'],
            $proof['usage_digest'], $proof['provider_attempt_id'], $held['id'], 2,
        ]), sodium_crypto_sign_secretkey($key)));
        $corrected = $f->ok($call($late, $refund['path']));
        self::assertSame('60', $corrected['settled_credits_minor']);
        self::assertSame('40', $corrected['refunded_credits_minor']);
        self::assertSame(bcadd($before, '40', 0), $f->remaining($pool));
        $f->ok($call($late, $refund['path']));
        self::assertSame(bcadd($before, '40', 0), $f->remaining($pool));
        $status = $vectors['commerce.reservations.status_v2'];
        foreach (['reservation_id' => $held['id'], 'external_reserve_key' => $held['id'],
            'external_capture_key' => $conservative['payload']['external_capture_key'], 'external_refund_key' => $payload['refund_key']] as $field => $value) {
            $read = $status['examples']['request'];
            $read['operation_id'] = (string) Str::uuid7();
            $read['payload'] = [$field => $value];
            $result = $f->ok($call($read, $status['path']));
            self::assertSame('settled', $result['state']);
            self::assertSame('40', $result['effects']['refund_effect']['credits_minor']);
        }
    }
}
