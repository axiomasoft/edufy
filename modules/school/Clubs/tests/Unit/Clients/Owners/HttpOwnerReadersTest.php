<?php

declare(strict_types=1);

use Clubs\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Clubs\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Clubs\Infrastructure\Clients\Identity\IdentityPrincipals;
use Clubs\Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory;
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

    $platform->plan(['platform.lifecycle_school_directory.school_ids' => ['scenario' => 'success', 'data' => ['result' => [OWNERS_SCHOOL]]]]);
    $directory = new HttpLifecycleSchoolDirectory($platformClient, $platformCtx('platform'));
    expect([...$directory->schoolIds()])->toBe([OWNERS_SCHOOL]);
    $platform->plan(['platform.lifecycle_school_directory.school_ids' => ['scenario' => 'unavailable']]);
    expect(fn () => $directory->schoolIds())->toThrow(CapabilityUnavailable::class);
});
