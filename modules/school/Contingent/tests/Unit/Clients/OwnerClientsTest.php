<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Contingent\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Contingent\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Contingent\Infrastructure\Clients\Moderation\HttpSanctionProjectionSource;
use Contingent\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;
use Contingent\Infrastructure\Clients\Notifications\HttpNotificationIntent;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/*
 * Consumer contract tests: the Contingent HTTP adapters → Edufy\Wire client → php -S double of the owner contract
 * (moderation, notifications; owner request/response schemas enforced by the double). Success maps into the port
 * shape; reject, unavailable and timeout fail closed with CapabilityUnavailable naming the owner.
 */

function contingentContractsDir(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/moderation')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

function contingentDouble(string $owner): DoubleServer
{
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';

    return (new DoubleServer(contingentContractsDir(), $owner, 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/contingent-'.$owner.'-'.bin2hex(random_bytes(4)), $autoload))->start();
}

function contingentContext(string $owner): Closure
{
    return fn (string $purpose, ?string $schoolId = null): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
        $schoolId === null
            ? ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => 'school.contingent.'.$purpose]
            : ['type' => 'school', 'owner' => $owner, 'id' => $schoolId, 'purpose' => 'school.contingent.'.$purpose]);
}

function contingentEndpointNowhere(): OwnerEndpoint
{
    return new OwnerEndpoint('school', 'moderation', 'http://127.0.0.1:9', str_repeat('n', 32), true);
}

const CONTINGENT_SCHOOL = '01920000-0000-7000-8000-0000000000a1';
const CONTINGENT_VERIFICATION = '01920000-0000-7000-8000-0000000000b1';
const CONTINGENT_USER = '01920000-0000-7000-8000-0000000000c1';

beforeEach(function (): void {
    $this->catalog = new ContractCatalog(contingentContractsDir());
});

afterEach(function (): void {
    foreach ($this->doubles ?? [] as $double) {
        $double->stop();
    }
});

it('maps a held prescreen into the port verdict and fails closed on every wire failure', function (string $scenario, ?string $reason, array $budget): void {
    $double = contingentDouble('moderation');
    $this->doubles = [$double];
    $port = new HttpPrescreenPort(new WireClient($this->catalog, $double->endpoint(), $budget), contingentContext('moderation'));
    $verification = ['id' => CONTINGENT_VERIFICATION, 'school_id' => CONTINGENT_SCHOOL, 'school_staff_id' => CONTINGENT_USER, 'documents' => ['diploma']];

    if ($reason === null) {
        $double->plan([HttpPrescreenPort::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'prescreen_id' => '01920000-0000-7000-8000-00000000f001', 'verdict' => 'held', 'status' => 'active', 'complete' => false,
            'current' => true, 'object_revision' => 0, 'policy_version' => 1, 'revision' => 1,
            'held_id' => '01920000-0000-7000-8000-00000000d001', 'reasons' => []]]]]);
        expect($port->start($verification))->toBe(['verdict' => 'hold', 'request_id' => '01920000-0000-7000-8000-00000000f001', 'reasons' => [], 'case_id' => '01920000-0000-7000-8000-00000000d001']);

        return;
    }
    $double->plan([HttpPrescreenPort::OPERATION => ['scenario' => $scenario, 'delay_ms' => 900]]);
    try {
        $port->start($verification);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('moderation')->and($e->reason)->toBe($reason);
    }
})->with([
    'success' => ['success', null, []],
    'reject' => ['reject', 'wire:invalid:not_applied', []],
    'unavailable' => ['unavailable', 'wire:unavailable:not_applied', []],
    'timeout' => ['timeout', 'wire:timeout:unknown', ['default' => 0.3]],
]);

it('refuses a prescreen without a subject before any call', function (): void {
    $port = new HttpPrescreenPort(new WireClient($this->catalog, contingentEndpointNowhere()), contingentContext('moderation'));

    expect(fn () => $port->start(['school_id' => CONTINGENT_SCHOOL]))
        ->toThrow(CapabilityUnavailable::class, 'school.moderation.prescreen.request');
});

it('answers fast-track and teaching sanction from the owner and fails closed when it is unavailable', function (): void {
    $double = contingentDouble('moderation');
    $this->doubles = [$double];
    $lookup = new HttpTeachingSanctionLookup(new WireClient($this->catalog, $double->endpoint()), contingentContext('moderation'));

    $double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => ['blocked' => false, 'sanction_ids' => []]]]]);
    expect($lookup->permitsFastTrack(CONTINGENT_USER))->toBeTrue()
        ->and($lookup->hasNoActiveTeachingSanction(CONTINGENT_USER))->toBeTrue();

    $double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => ['blocked' => true, 'sanction_ids' => [CONTINGENT_VERIFICATION]]]]]);
    expect($lookup->permitsFastTrack(CONTINGENT_USER))->toBeFalse()
        ->and($lookup->hasNoActiveTeachingSanction(CONTINGENT_USER))->toBeFalse();

    $double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => $lookup->permitsFastTrack(CONTINGENT_USER))
        ->toThrow(CapabilityUnavailable::class, 'school.moderation.sanctions.check');
});

it('rejects contradictory sanction facts and preserves unknown outcomes for teaching admission', function (): void {
    $double = contingentDouble('moderation');
    $this->doubles = [$double];
    $lookup = new HttpTeachingSanctionLookup(new WireClient($this->catalog, $double->endpoint(), ['default' => 0.2]), contingentContext('moderation'));
    foreach ([['blocked' => false, 'sanction_ids' => [CONTINGENT_VERIFICATION]], ['blocked' => true, 'sanction_ids' => []]] as $facts) {
        $double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
        expect(fn () => $lookup->hasNoActiveTeachingSanction(CONTINGENT_USER))->toThrow(CapabilityUnavailable::class);
    }
    $double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'timeout', 'delay_ms' => 400]]);
    try {
        $lookup->permitsFastTrack(CONTINGENT_USER);
        $this->fail('A timeout must never allow teaching.');
    } catch (CapabilityUnavailable $error) {
        expect($error->reason)->toBe('wire:timeout:unknown');
    }
});

it('submits a notification intent and fails closed on reject', function (): void {
    $double = contingentDouble('notifications');
    $this->doubles = [$double];
    $intent = new HttpNotificationIntent(new WireClient($this->catalog, $double->endpoint()),
        fn (string $purpose): CallContext => (contingentContext('notifications'))($purpose, CONTINGENT_SCHOOL));
    $submit = fn (): string => $intent->submit(category: 'enrollment', authorizationRef: 'school:'.CONTINGENT_SCHOOL.':transfer:'.CONTINGENT_VERIFICATION,
        revision: 1, purpose: 'contingent.transfer.complete', purposeVersion: 1, recipientIds: [CONTINGENT_USER],
        deliveryKey: 'contingent.transfer:'.CONTINGENT_VERIFICATION.':transfer.complete:'.CONTINGENT_SCHOOL.':'.hash('sha256', CONTINGENT_USER));

    $double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'success']]);
    expect($submit())->toBeString()->not->toBe('');

    $double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'reject']]);
    expect($submit)->toThrow(CapabilityUnavailable::class, 'school.notifications.intents.submit');
});

it('reads parent links from the identity owner and fails closed when it does not answer', function (): void {
    $double = contingentDouble('identity');
    $this->doubles = [$double];
    $reader = new HttpParentRelationshipReader(new WireClient($this->catalog, $double->endpoint(), ['default' => 0.3]),
        fn (string $purpose): CallContext => (contingentContext('identity'))($purpose));
    $parent = '01920000-0000-7000-8000-0000000000d1';
    $other = '01920000-0000-7000-8000-0000000000d2';

    expect($reader->childrenAmong($parent, []))->toBe([])->and($reader->parentsForStudents([]))->toBe([]);

    $links = fn (array $rows): array => ['identity.guardianship.read' => ['scenario' => 'success', 'data' => ['result' => ['links' => $rows]]]];
    $double->plan($links([['parent_id' => $parent, 'student_id' => CONTINGENT_USER]]));
    expect($reader->childrenAmong($parent, [CONTINGENT_USER, CONTINGENT_USER]))->toBe([CONTINGENT_USER])
        ->and($reader->studentIdsForParent($parent))->toBe([CONTINGENT_USER])
        ->and($reader->linksParentToStudent($parent, CONTINGENT_USER))->toBeTrue();
    $double->plan($links([['parent_id' => $parent, 'student_id' => CONTINGENT_USER], ['parent_id' => $other, 'student_id' => CONTINGENT_USER]]));
    expect($reader->parentsForStudents([CONTINGENT_USER]))->toBe([CONTINGENT_USER => [$parent, $other]]);

    foreach (['unavailable' => [], 'reject' => [], 'timeout' => ['delay_ms' => 900]] as $scenario => $extra) {
        $double->plan(['identity.guardianship.read' => ['scenario' => $scenario, ...$extra]]);
        try {
            $reader->linksParentToStudent($parent, CONTINGENT_USER);
            $this->fail('expected CapabilityUnavailable on '.$scenario);
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('identity')->and($e->operation)->toBe('school.identity.guardianship.read');
        }
    }
});

it('uses all four explicitly scoped sanction export operations and rejects unavailable exports', function (): void {
    $double = contingentDouble('moderation');
    $this->doubles = [$double];
    $source = new HttpSanctionProjectionSource(new WireClient($this->catalog, $double->endpoint()), contingentContext('moderation'));
    foreach ([CONTINGENT_SCHOOL, null] as $school) {
        $prefix = 'moderation.sanctions.'.($school === null ? 'platform_' : '');
        $metadata = ['snapshot_id' => '01920000-0000-7000-8000-00000000e001', 'source_epoch' => '01920000-0000-7000-8000-00000000e002',
            'covered_scope' => ['type' => $school === null ? 'platform' : 'school', 'id' => $school],
            'snapshot_watermark' => '9223372036854775800', 'watermark' => '9223372036854775801', 'expires_at' => '2026-10-29T00:00:00Z', 'complete' => true];
        $snapshot = array_replace($metadata, ['watermark' => $metadata['snapshot_watermark'], 'records' => [], 'continuation' => null, 'replay_cursor' => 'owner-replay']);
        $changes = $metadata + ['changes' => [], 'cursor' => 'owner-next'];
        $double->plan([$prefix.'snapshot' => ['scenario' => 'success', 'data' => $snapshot],
            $prefix.'changes' => ['scenario' => 'success', 'data' => $changes]]);
        expect($source->snapshot($school, null, 1))->toBe($snapshot)
            ->and($source->snapshot($school, 'owner-page', 1))->toBe($snapshot)
            ->and($source->changes($school, 'owner-replay', 1))->toBe($changes);
        $double->plan([$prefix.'snapshot' => ['scenario' => 'unavailable']]);
        expect(fn () => $source->snapshot($school, null, 1))->toThrow(CapabilityUnavailable::class);
    }
});
