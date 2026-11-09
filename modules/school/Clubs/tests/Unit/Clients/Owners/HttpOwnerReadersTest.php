<?php

declare(strict_types=1);

use Clubs\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Clubs\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Clubs\Infrastructure\Clients\Identity\IdentityPrincipals;
use Clubs\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** Clubs consumer adapters (parent links, student age, lifecycle directory) against owner contract doubles. */
const OWNERS_SCHOOL = '01920000-0000-7000-8000-0000000009c1';
const OWNERS_A = '01920000-0000-7000-8000-0000000009c2';
const OWNERS_B = '01920000-0000-7000-8000-0000000009c3';

function ownersDouble(string $owner): array
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/'.$owner)) {
            break;
        }
    }
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog($dir.'/contracts');
    $double = (new DoubleServer($catalog->contractsDir, $owner, 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/clubs-'.$owner.'-'.bin2hex(random_bytes(4)), $autoload))->start();

    return [$double, new WireClient($catalog, $double->endpoint(), ['default' => 0.3])];
}

afterEach(function (): void {
    foreach ($this->doubles ?? [] as $double) {
        $double->stop();
    }
});

it('reads parent links, student age and the lifecycle school list; owner outages surface as unavailable', function (): void {
    [$identity, $identityClient] = ownersDouble('identity');
    [$platform, $platformClient] = ownersDouble('platform');
    $this->doubles = [$identity, $platform];
    $platformCtx = fn (string $owner): Closure => fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => $purpose]);

    $identity->plan(['identity.guardianship.read' => ['scenario' => 'success', 'data' => ['result' => ['links' => [['parent_id' => OWNERS_A, 'student_id' => OWNERS_B]]]]]]);
    $links = new HttpParentRelationshipReader($identityClient, $platformCtx('identity'));
    expect($links->childrenAmong(OWNERS_A, [OWNERS_B]))->toBe([OWNERS_B]);
    $identity->plan(['identity.guardianship.read' => ['scenario' => 'unavailable']]);
    expect(fn () => $links->childrenAmong(OWNERS_A, [OWNERS_B]))->toThrow(CapabilityUnavailable::class);

    $principal = ['account_id' => OWNERS_B, 'exists' => true, 'canonical_id' => OWNERS_B, 'history_ids' => [OWNERS_B], 'status' => 'active',
        'writable' => true, 'platform_administrator' => false, 'notifiable' => true, 'age' => ['years' => null, 'band' => null, 'minor' => null]];
    $identity->plan(['identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [$principal]]]]]);
    $ages = new HttpStudentAgeReader(new IdentityPrincipals($identityClient));
    expect($ages->isMinor(OWNERS_B))->toBeNull();
    $identity->plan(['identity.principal.resolve' => ['scenario' => 'unavailable']]);
    $ages = new HttpStudentAgeReader(new IdentityPrincipals($identityClient)); // a new request: no memoized answer
    expect(fn () => $ages->isMinor(OWNERS_B))->toThrow(CapabilityUnavailable::class);

    $platform->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'success', 'data' => ['result' => ['acknowledgement_id' => OWNERS_A, 'version' => 1, 'total' => 1, 'school_ids' => [OWNERS_SCHOOL], 'next_offset' => null]]]]);
    $directory = new HttpAcknowledgedLifecycleSchoolDirectory($platformClient, $platformCtx('platform'));
    expect([...$directory->schoolIds()])->toBe([OWNERS_SCHOOL]);
    $platform->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'unavailable']]);
    expect(fn () => $directory->schoolIds())->toThrow(CapabilityUnavailable::class);
});

it('preserves acknowledged school ordering without consulting tenant inventory', function (): void {
    [$platform, $client] = ownersDouble('platform');
    $this->doubles = [$platform];
    $ids = [OWNERS_B, OWNERS_SCHOOL];
    $platform->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'success', 'data' => ['result' => ['acknowledgement_id' => '01920000-0000-7000-8000-000000000099', 'version' => 1, 'total' => count($ids), 'school_ids' => $ids, 'next_offset' => null]]]]);
    $scopes = [];
    $directory = new HttpAcknowledgedLifecycleSchoolDirectory($client, function (string $purpose) use (&$scopes): CallContext {
        $scope = ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose];
        $scopes[] = $scope;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), $scope);
    });

    expect([...$directory->schoolIds()])->toBe($ids)
        ->and($scopes)->toBe([['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle_school_directory.read']]);
});

it('refuses an empty or malformed acknowledgement before yielding a school', function (array $ids): void {
    [$platform, $client] = ownersDouble('platform');
    $this->doubles = [$platform];
    $platform->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'success', 'data' => ['result' => ['acknowledgement_id' => '01920000-0000-7000-8000-000000000099', 'version' => 1, 'total' => count($ids), 'school_ids' => $ids, 'next_offset' => null]]]]);
    $directory = new HttpAcknowledgedLifecycleSchoolDirectory($client, fn (string $purpose): CallContext => new CallContext(
        CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose],
    ));
    $seen = [];
    try {
        foreach ($directory->schoolIds() as $id) {
            $seen[] = $id;
        }
        $this->fail('An invalid acknowledgement supplied schools.');
    } catch (CapabilityUnavailable) {
        expect($seen)->toBe([]);
    }
})->with(['empty' => [[]], 'empty tail' => [[OWNERS_SCHOOL, '']], 'non-string tail' => [[OWNERS_SCHOOL, null]], 'object' => [['school' => OWNERS_SCHOOL]]]);

it('keeps directory failure unavailable even when tenant inventory would succeed', function (string $scenario): void {
    [$platform, $client] = ownersDouble('platform');
    $this->doubles = [$platform];
    $platform->plan([
        'platform.lifecycle_school_directory.read' => ['scenario' => $scenario, 'delay_ms' => 900],
        'platform.tenants.read' => ['scenario' => 'success', 'data' => ['result' => [
            'tenants' => [['id' => OWNERS_SCHOOL, 'state' => true]], 'next_after_id' => null,
        ]]],
    ]);
    $directory = new HttpAcknowledgedLifecycleSchoolDirectory($client, fn (string $purpose): CallContext => new CallContext(
        CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose],
    ));

    expect(fn () => $directory->schoolIds())->toThrow(CapabilityUnavailable::class);
})->with(['unavailable', 'reject', 'timeout']);
