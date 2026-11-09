<?php

declare(strict_types=1);

namespace Identity\Application\ReviewerRelay;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Identity\Application\Ports\Government\ReviewerAdmission;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\LoginSession;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Session-local decision references contain no input body or authentication material. No automatic retries. */
final readonly class RelayReviewerApproval
{
    public const string REFERENCES = 'government_reviewer_references';

    /** @param \Closure(): ReviewerAdmission $government */
    public function __construct(private IdentitySessionGate $sessions, private ExchangeActorCredential $exchange,
        private \Closure $government) {}

    public function execute(Session $browser, array $input, bool $status = false): WireResult
    {
        $this->validate($input, $status);
        if (DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $account = $browser->get('identity_account_id');
        if (! is_string($account) || $this->sessions->current($browser->getId(), $account) === null) {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        // Serialize only reference updates on the existing login row; commit and release before any owner IO.
        DB::transaction(function () use ($browser, $input, $status, $account): void {
            LoginSession::query()->whereKey($browser->getId())->lockForUpdate()->firstOrFail();
            $browser->start();
            if ($browser->get('identity_account_id') !== $account || $this->sessions->current($browser->getId(), $account) === null) {
                throw new WireException(ErrorCode::Unauthenticated);
            }
            $refs = $browser->get(self::REFERENCES, []);
            $s = strtolower($input['operation_id']);
            $hash = $status ? null : hash('sha256', json_encode([
                'operation' => 'government.vetting.approve', 'account_id' => $account,
                'verification_id' => strtolower($input['verification_id']), 'ministry_id' => strtolower($input['ministry_id']),
                'expected_revision' => $input['expected_revision'], 'basis_verified' => true, 'review_notes' => $input['review_notes'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $ref = $refs[$s] ?? null;
            if ($ref !== null && ($ref['account_id'] !== $account || $ref['verification_id'] !== strtolower($input['verification_id'])
                || $ref['ministry_id'] !== strtolower($input['ministry_id'])
                || (! $status && $ref['command_hash'] !== null && ! hash_equals($ref['command_hash'], $hash)))) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
            if ($ref === null && count($refs) >= 4) {
                throw new WireException(ErrorCode::Conflict);
            }
            $rate = $browser->get('government_reviewer_rate', ['minute' => intdiv(time(), 60), 'count' => 0]);
            if ($rate['minute'] !== intdiv(time(), 60)) {
                $rate = ['minute' => intdiv(time(), 60), 'count' => 0];
            }
            if ($rate['count'] >= 10) {
                throw new WireException(ErrorCode::RateLimited);
            }
            $rate['count']++;
            $refs[$s] = ['operation_id' => $s, 'account_id' => $account, 'verification_id' => strtolower($input['verification_id']),
                'ministry_id' => strtolower($input['ministry_id']), 'expected_revision' => $status ? ($ref['expected_revision'] ?? null) : $input['expected_revision'],
                'command_hash' => $status ? ($ref['command_hash'] ?? null) : $hash, 'created_at' => $ref['created_at'] ?? time()];
            $browser->put(self::REFERENCES, $refs);
            $browser->put('government_reviewer_rate', $rate);
            $browser->save();
        });
        $current = $this->sessions->current($browser->getId(), $account);
        if ($current === null) {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        $g = $f = null;
        try {
            $g = $this->exchange->execute($current, 'government');
            $f = $this->exchange->execute($current, 'files');
            if ($g === null || $f === null) {
                throw new WireException(ErrorCode::Unauthenticated);
            }
            $operation = $status ? 'approval_status' : 'approve';
            $payload = ['verification_id' => strtolower($input['verification_id'])];
            if ($status) {
                $payload['approval_operation_id'] = strtolower($input['operation_id']);
            } else {
                $payload += ['basis_verified' => true, 'review_notes' => $input['review_notes']];
            }

            /** @var ReviewerAdmission $government */
            $government = ($this->government)();

            return $government->call('government.vetting.'.$operation, $payload,
                new CallContext(strtolower($input['operation_id']), CallContext::uuid(),
                    ['type' => 'government', 'owner' => 'government', 'id' => strtolower($input['ministry_id']), 'purpose' => 'vetting.'.$operation],
                    $g['actor_credential'], expectedRevision: $status ? null : $input['expected_revision']), $f['actor_credential']);
        } finally {
            unset($g, $f);
        }
    }

    private function validate(array $input, bool $status): void
    {
        $rules = ['operation_id' => ['required', 'uuid'], 'verification_id' => ['required', 'uuid'], 'ministry_id' => ['required', 'uuid']];
        if (! $status) {
            $rules += ['expected_revision' => ['required', 'integer', 'min:0'], 'basis_verified' => ['required'], 'review_notes' => ['present', 'nullable', 'string', 'max:2000']];
        }
        if (array_diff(array_keys($input), array_keys($rules)) !== [] || Validator::make($input, $rules)->fails()
            || (! $status && (! is_int($input['expected_revision']) || $input['basis_verified'] !== true))) {
            throw new WireException(ErrorCode::Invalid);
        }
    }
}
