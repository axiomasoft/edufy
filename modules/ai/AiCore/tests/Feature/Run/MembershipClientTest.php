<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use AiCore\Infrastructure\Clients\Identity\HttpSchoolMembershipReader;
use AiCore\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

uses(ServiceTestCase::class);

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-membership-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->tenant = app(TenantContext::class);
    $this->reader = new HttpSchoolMembershipReader(new WireClient($catalog, $this->double->endpoint()), $this->tenant);
    $this->school = '01920000-0000-7000-8000-000000000001';
    $this->student = '01920000-0000-7000-8000-000000000002';
    $this->facts = ['student' => true, 'parent' => false, 'positions' => ['teacher'], 'homeroom_class_ids' => [$this->school]];
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('maps the selector and scoped facts without turning the selector into a grant', function (): void {
    $this->double->plan([
        'identity.school_membership_reader.school_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->school]]],
        'identity.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $this->facts]],
    ]);
    expect($this->reader->schoolIds($this->student))->toBe([$this->school]);
    $facts = $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->inSchool($this->student, $this->school));
    expect($facts->student)->toBeTrue()->and($facts->parent)->toBeFalse()
        ->and($facts->positions)->toBe(['teacher'])->and($facts->homeroomClassIds)->toBe([$this->school]);
});

it('keeps answered no-membership and empty selectors distinct from owner failure', function (): void {
    $this->double->plan([
        'identity.school_membership_reader.school_ids' => ['scenario' => 'success', 'data' => ['result' => []]],
        'identity.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => [
            'student' => false, 'parent' => false, 'positions' => [], 'homeroom_class_ids' => [],
        ]]],
    ]);
    expect($this->reader->schoolIds($this->student))->toBe([]);
    $facts = $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->inSchool($this->student, $this->school));
    expect($facts->hasMembership())->toBeFalse();
});

it('reads fresh facts after membership withdrawal', function (): void {
    $this->double->plan(['identity.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $this->facts]]]);
    $read = fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->inSchool($this->student, $this->school));
    expect($read()->student)->toBeTrue();
    $this->facts['student'] = false;
    $this->double->plan(['identity.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $this->facts]]]);
    expect($read()->student)->toBeFalse();
});

it('fails closed on owner refusal and outage', function (string $scenario): void {
    $this->double->plan(['identity.school_membership_reader.school_ids' => ['scenario' => $scenario]]);
    expect(fn () => $this->reader->schoolIds($this->student))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('refuses malformed authority fields from the owner', function (): void {
    $this->facts['positions'] = [123];
    $this->double->plan(['identity.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $this->facts]]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->inSchool($this->student, $this->school)))
        ->toThrow(CapabilityUnavailable::class);
});

it('refuses facts about another school even when the owner would answer', function (): void {
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->inSchool($this->student, $this->student)))
        ->toThrow(LogicException::class);
});

it('does not supply membership for an invalid subject reference', function (): void {
    expect(fn () => $this->reader->schoolIds('invalid'))->toThrow(CapabilityUnavailable::class);
});

it('uses the configured provider binding and names absent configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(SchoolMembershipReader::class))->toBeInstanceOf(HttpSchoolMembershipReader::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(SchoolMembershipReader::class))->toBeInstanceOf(IdentitySchoolMembershipReader::class);
});
