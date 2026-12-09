<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\StaffIdentityRelay;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final readonly class AdminScopeAuthorizationMiddleware
{
    public function __construct(private StaffIdentityRelay $relay) {}

    public function handle(Request $request, Closure $next): Response
    {
        [$operation, $permission, $scopes, $defaults] = $request->route()->getAction('admin_operation');
        $correlation = $request->attributes->get('admin.correlation');
        $account = $request->attributes->get('admin.account');
        $type = $request->input('scope_type', 'platform');
        $id = $request->input('scope_id');
        $platformSchool = $request->input('target_school_id');
        if ($platformSchool !== null) {
            abort_unless($type === 'platform' && (str_starts_with($operation, 'files.')
                || in_array($operation, ['commerce.ledger.read', 'commerce.documents.list', 'community.visibility.check'], true)), 403);
            abort_unless(is_string($platformSchool) && Str::isUuid($platformSchool), 422);
            $platformSchool = strtolower($platformSchool);
        }
        abort_unless(in_array($type, $scopes, true), 403);
        abort_unless($type === 'platform' ? $id === null : is_string($id) && Str::isUuid($id), 422);
        if ($id !== null) {
            $id = strtolower($id);
        }

        $payload = $this->payload($request);
        foreach ($defaults as $key => $value) {
            abort_if(array_key_exists($key, $payload) && $payload[$key] !== $value, 422);
            $payload[$key] = $value;
        }
        foreach (['actor_id', 'viewer_id', 'account_id', 'actor_ref'] as $key) {
            // ledger.account_id is a financial resource identifier rather than an actor.
            if (array_key_exists($key, $payload) && ! ($key === 'account_id' && $operation === 'commerce.ledger.read')) {
                abort_unless($payload[$key] === ($key === 'actor_ref' ? 'user:'.$account : $account), 403);
            }
        }
        $targetSchool = $payload['school_id'] ?? null;
        if ($targetSchool !== null) {
            abort_unless(is_string($targetSchool) && Str::isUuid($targetSchool), 422);
            $targetSchool = strtolower($targetSchool);
            $payload['school_id'] = $targetSchool;
        }
        [$owner] = explode('.', $operation, 2);
        if ($operation === 'files.drive.nodes.list' && in_array($payload['drive_profile'] ?? null, ['crm-school-vault', 'crm_school_vault'], true)) {
            $permission = 'crm.read';
            $payload['drive_profile'] = 'crm-school-vault';
        }
        $credential = $this->relay->credential($request, $owner, $type === 'school' ? $id : null, ['app.admin.'.$permission]);
        if ($type === 'school') {
            abort_if($targetSchool !== null && $targetSchool !== $id, 403);
            if ($operation === 'moderation.case_status.read') {
                // The report lookup is intentionally cross-school in the owner contract.
                $subject = $payload['subject_type'] ?? null;
                abort_if($subject === 'report' || ($subject === 'school' && ($payload['subject_id'] ?? null) !== $id), 403);
            }
            if ($operation === 'ai.controllm.reconciliations.list') {
                $payload['school_id'] = $id;
            }
        } elseif ($type === 'ministry') {
            abort_unless($id !== null, 422);
            abort_if($operation === 'ai.controllm.spend.read' && $targetSchool === null, 422);
            $this->authorizeMinistry($request, $account, $id, $targetSchool, $correlation);
        }
        if ($type === 'platform' || $operation === 'commerce.payments.reconcile') {
            $grant = $this->relay->facts($this->relay->call('identity.global_grants.evaluate', [
                'actor_id' => $account, 'permission' => 'platform.administer', 'context' => ['platform_only' => true],
            ], $correlation, 'platform', null));
            abort_unless(($grant['allowed'] ?? false) === true && ($grant['basis'] ?? null) === 'platform_admin', 403);
        }

        if ($platformSchool !== null) {
            // The grant is platform-wide, while these owners operate inside the selected resource tenant.
            abort_if($targetSchool !== null && $targetSchool !== $platformSchool, 403);
            [$type, $id] = ['school', $platformSchool];
        }
        $operationId = $request->header('Idempotency-Key');
        $revision = $request->input('expected_revision');
        abort_if($operationId !== null && ! Str::isUuid($operationId), 422);
        abort_if($revision !== null && (! is_int($revision) || $revision < 0), 422);
        $request->attributes->set('admin.call', [$operation, $payload, $type, $id, $credential, $operationId, $revision]);

        return $next($request);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $input = $request->all();
        $payload = $input['payload'] ?? null;
        if (is_string($payload) && $request->isMethod('GET')) {
            $payload = json_decode($payload, true);
            abort_unless(is_array($payload), 422);
        }
        if ($payload === null) {
            unset($input['scope_type'], $input['scope_id'], $input['target_school_id'], $input['expected_revision'], $input['payload']);
            $payload = $input;
        }
        abort_unless(is_array($payload) && ($payload === [] || ! array_is_list($payload)), 422);
        $limit = $payload['limit'] ?? null;
        if ($request->isMethod('GET') && is_string($limit) && ctype_digit($limit)) {
            $payload['limit'] = (int) $limit;
        }

        return $payload;
    }

    private function authorizeMinistry(Request $request, string $account, string $ministry, ?string $school, string $correlation): void
    {
        // Government attests the school's current jurisdiction. The staff grant is deployment-owned,
        // as in Commerce's billing-profile policy, and is keyed by the authenticated Identity account.
        $grants = config('admin.ministry_grants', json_decode((string) Env::get('ADMIN_MINISTRY_GRANTS', '{}'), true));
        $ministries = $grants[$account] ?? null;
        abort_unless(is_array($ministries) && in_array($ministry, $ministries, true), 403);
        if ($school !== null) {
            $credential = $this->relay->credential($request, 'government', null, []);
            $jurisdiction = $this->relay->facts($this->relay->call('government.jurisdictions.read',
                ['school_id' => $school], $correlation, 'school', $school, $credential));
            abort_unless(($jurisdiction['authority_id'] ?? null) === $ministry, 403);
        }
    }
}
