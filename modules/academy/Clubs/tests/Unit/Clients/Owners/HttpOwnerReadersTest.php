<?php

declare(strict_types=1);

use Clubs\Application\Ports\School\ScheduleAudience;
use Clubs\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Clubs\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Clubs\Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory;
use Clubs\Infrastructure\Clients\School\HttpScheduleSource;
use Clubs\Infrastructure\Clients\School\HttpSchoolReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** C3.1 Clubs consumer adapters (schedule source, school reader, parent links, lifecycle directory) against owner contract doubles. */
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
    $double = (new DoubleServer($catalog->contractsDir, $owner, 'academy',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/clubs-'.$owner.'-'.bin2hex(random_bytes(4)), $autoload))->start();

    return [$double, new WireClient($catalog, $double->endpoint(), ['default' => 0.3])];
}

afterEach(function (): void {
    foreach ($this->doubles ?? [] as $double) {
        $double->stop();
    }
});

it('reads schedule facts in the school scope and fails closed on a malformed or missing answer', function (): void {
    [$double, $client] = ownersDouble('school');
    $this->doubles = [$double];
    $source = new HttpScheduleSource($client, fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
        ['type' => 'school', 'owner' => 'school', 'id' => OWNERS_SCHOOL, 'purpose' => $purpose]));
    $row = ['subject_id' => OWNERS_A, 'class_id' => OWNERS_B, 'group_id' => null, 'teacher_id' => null, 'academic_year_id' => OWNERS_B, 'grade' => 5, 'active' => true, 'calendar_class_id' => OWNERS_B];
    $double->plan(['school.schedule_source.audiences' => ['scenario' => 'success', 'data' => ['result' => [$row]]],
        'school.schedule_source.calendar' => ['scenario' => 'success', 'data' => ['result' => [['type' => 'holiday', 'weekday' => null, 'grade' => null, 'class_id' => null]]]],
        'school.schedule_source.term_starts_on' => ['scenario' => 'success', 'data' => ['result' => '2026-09-01']]]);

    $audience = $source->audiences([OWNERS_A])[OWNERS_A];
    expect($audience)->toEqual(new ScheduleAudience(OWNERS_A, OWNERS_B, null, null, OWNERS_B, 5, true, OWNERS_B))
        ->and($source->calendar('2026-10-12')[0]->type)->toBe('holiday')
        ->and($source->termStartsOn($audience, '2026-10-12'))->toBe('2026-09-01')
        ->and($source->audiences([]))->toBe([]);

    $double->plan(['school.schedule_source.calendar' => ['scenario' => 'success', 'data' => ['result' => [['weekday' => 1]]]]]);
    expect(fn () => $source->calendar('2026-10-12'))->toThrow(CapabilityUnavailable::class);
    $double->plan(['school.schedule_source.calendar' => ['scenario' => 'unavailable']]);
    expect(fn () => $source->calendar('2026-10-12'))->toThrow(CapabilityUnavailable::class);
});

it('reads school facts, parent links and the lifecycle school list; owner outages surface as unavailable', function (): void {
    [$school, $schoolClient] = ownersDouble('school');
    [$identity, $identityClient] = ownersDouble('identity');
    [$platform, $platformClient] = ownersDouble('platform');
    $this->doubles = [$school, $identity, $platform];
    $schoolCtx = fn (string $id, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $id, 'purpose' => $purpose]);
    $platformCtx = fn (string $owner): Closure => fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => $purpose]);

    $school->plan(['school.school_reader.get' => ['scenario' => 'success', 'data' => ['result' => ['id' => OWNERS_SCHOOL, 'timezone' => 'Europe/Moscow', 'is_active' => true]]]]);
    $reader = new HttpSchoolReader($schoolClient, $schoolCtx);
    expect($reader->get(OWNERS_SCHOOL)?->timezone)->toBe('Europe/Moscow');
    $school->plan(['school.school_reader.get' => ['scenario' => 'unavailable']]);
    expect(fn () => $reader->get(OWNERS_SCHOOL))->toThrow(CapabilityUnavailable::class);

    $identity->plan(['identity.parent_relationship_reader.links_parent_to_student' => ['scenario' => 'success', 'data' => ['result' => true]]]);
    $links = new HttpParentRelationshipReader($identityClient, $platformCtx('identity'));
    expect($links->linksParentToStudent(OWNERS_A, OWNERS_B))->toBeTrue();
    $identity->plan(['identity.parent_relationship_reader.links_parent_to_student' => ['scenario' => 'unavailable']]);
    expect(fn () => $links->linksParentToStudent(OWNERS_A, OWNERS_B))->toThrow(CapabilityUnavailable::class);

    $identity->plan(['identity.student_age_reader.is_minor' => ['scenario' => 'success', 'data' => ['result' => null]]]);
    $ages = new HttpStudentAgeReader($identityClient, $platformCtx('identity'));
    expect($ages->isMinor(OWNERS_B))->toBeNull();
    $identity->plan(['identity.student_age_reader.is_minor' => ['scenario' => 'success', 'data' => ['result' => 'yes']]]);
    expect(fn () => $ages->isMinor(OWNERS_B))->toThrow(CapabilityUnavailable::class);

    $platform->plan(['platform.lifecycle_school_directory.school_ids' => ['scenario' => 'success', 'data' => ['result' => [OWNERS_SCHOOL]]]]);
    $directory = new HttpLifecycleSchoolDirectory($platformClient, $platformCtx('platform'));
    expect([...$directory->schoolIds()])->toBe([OWNERS_SCHOOL]);
    $platform->plan(['platform.lifecycle_school_directory.school_ids' => ['scenario' => 'unavailable']]);
    expect(fn () => $directory->schoolIds())->toThrow(CapabilityUnavailable::class);
});
