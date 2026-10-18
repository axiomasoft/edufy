<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(
    isset($input['school']) ? new TenantKey('school', $input['school']) : TenantKey::platform(),
    function () use ($input): array {
        $decisions = app(PrescreenDecisions::class);
        $id = $input['verdict'] ?? null;
        $value = null;
        if (in_array($input['action'], ['resolve', 'revoke'], true)
            && ! in_array($input['actor'], json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR), true)) {
            throw new RuntimeException('Named human attribution fixture requires a committed canonical account.');
        }
        if ($input['action'] === 'resolve') {
            $verdict = PrescreenVerdict::query()->findOrFail($id);
            $held = HeldContent::query()->findOrFail($verdict->held_id);
            // Actual owner queue + verdict completion. Canonical attribution is not trusted human authority proof.
            $resolution = $input['resolved_verdict'] ?? 'allow';
            if (! in_array($resolution, ['allow', 'reject'], true)) {
                throw new RuntimeException('Unknown owner-local completion fixture verdict.');
            }
            $value = app(ResolveHeldContent::class)->execute($held->id,
                ['verdict' => $resolution, 'original_body' => $held->original_body, 'reasons' => ['Owner-local completion fixture.']], $input['actor']);
        } elseif ($input['action'] === 'revoke') {
            if ($input['fail_outbox'] ?? false) {
                DB::listen(function ($query): void {
                    if (str_starts_with($query->sql, 'insert into "carrier_outbox"')
                        && in_array('moderation.verdict.revoked', $query->bindings, true)) {
                        throw new RuntimeException('Named producer fault after revoke outbox insert.');
                    }
                });
            }
            try {
                $value = $decisions->revoke($id, $input['actor'], $input['expected_revision'] ?? null, 'KB withdrawal proof');
            } catch (RuntimeException $error) {
                if (! ($input['fail_outbox'] ?? false) || $error->getMessage() !== 'Named producer fault after revoke outbox insert.') {
                    throw $error;
                }
                $value = ['rolled_back' => true];
            }
        } elseif ($input['action'] === 'relay') {
            if ($input['empty_catalog_fixture'] ?? false) {
                // Explicit historical binary configuration, before the first SQL publication; never rewrite SQL recipients.
                $document = json_decode(file_get_contents(dirname(__DIR__, 2).'/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
                foreach ($document['events'] as &$event) {
                    if ($event['name'] === 'moderation.verdict.revoked') {
                        $event['subscribers'] = [];
                    }
                }
                unset($event);
                app()->instance(EventRegistry::class, new LocalEventRegistry(app(), ['Moderation' => $document]));
            }
            if (isset($input['retry_append'])) {
                // Named crash-before-local-marker fixture; the original SQL publication remains untouched.
                DB::table('carrier_outbox')->where('id', $input['retry_append'])->update(['relayed_at' => null]);
            }
            $value = ['published' => app(Relay::class)->publishPending(),
                'recipients' => app(EventRegistry::class)->definition('moderation.verdict.revoked', 1)['subscribers']];
        } elseif ($input['action'] !== 'inspect') {
            throw new RuntimeException('Unknown KB producer fixture action.');
        }
        $verdict = $id === null ? null : PrescreenVerdict::query()->findOrFail($id);
        $outbox = DB::table('carrier_outbox')->where('name', 'moderation.verdict.revoked');
        if ($id !== null) {
            $outbox->whereRaw("payload->>'verdict_id' = ?", [$id]);
        }

        return ['value' => $value, 'audit_markers' => DB::table('carrier_outbox')->where('name', 'owner.audit.recorded')
            ->get(['id', 'status', 'last_error', 'relayed_at', 'delivered_at'])->all(), 'verdict' => $verdict?->only([
                'id', 'owner', 'object_type', 'object_id', 'object_revision', 'content_hash', 'school_id',
                'policy_version', 'verdict', 'status', 'revision', 'preparation',
            ]), 'outbox' => $outbox->orderBy('id')->get()->all(),
            'audit_count' => $id === null ? null : count(array_filter(app(AuditReadFeed::class)->forAction('moderation.verdict.revoked'),
                static fn (array $row): bool => $row['record']->objectId === $id))];
    },
);
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'backend_pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, 'pid' => getmypid(),
    'foreign_content_loaded' => class_exists('ContentStudio\Domain\Knowledge\Models\KbEntry', false),
    'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
