<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Social\Infrastructure\Clients\School\HttpSchoolAudience;

/** School consumer adapter against the school contract double (component result, not integration). */
const SOCIAL_SCHOOL = '01920000-0000-7000-8000-0000000005a1';
const SOCIAL_CLASS = '01920000-0000-7000-8000-0000000005c1';
const SOCIAL_STUDENT = '01920000-0000-7000-8000-0000000005d1';

function socialSchoolContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/school')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(socialSchoolContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'community',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/social-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->scopes = [];
    $this->audience = new HttpSchoolAudience(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        function (string $purpose, ?string $schoolId): CallContext {
            $this->scopes[] = $schoolId;

            return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId ?? SOCIAL_SCHOOL, 'purpose' => $purpose]);
        });
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps every roster read from the school owner in the school scope', function (): void {
    $this->double->plan([
        'school.enrollment.verify' => ['scenario' => 'success', 'data' => ['result' => ['students' => [
            ['student_id' => SOCIAL_STUDENT, 'enrolled' => true, 'class_ids' => [SOCIAL_CLASS]],
        ]]]],
        'school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => ['actor_ids' => [SOCIAL_STUDENT], 'complete' => true]]],
        'school.structure.read' => ['scenario' => 'success', 'data' => ['result' => [
            'school' => null, 'academic_year' => null, 'max_active_grade' => null,
            'classes' => [['id' => SOCIAL_CLASS, 'school_id' => SOCIAL_SCHOOL, 'academic_year_id' => SOCIAL_SCHOOL,
                'grade' => 7, 'is_active' => true, 'year_is_current' => false]],
        ]]],
    ]);

    expect($this->audience->isStudentEnrolled(SOCIAL_STUDENT, SOCIAL_SCHOOL))->toBeTrue()
        ->and($this->audience->classStudentIds(SOCIAL_CLASS, true))->toBe([SOCIAL_STUDENT])
        ->and($this->audience->schoolStudentIds(SOCIAL_SCHOOL))->toBe([SOCIAL_STUDENT])
        ->and($this->audience->classArchiveFacts(SOCIAL_CLASS))->toBe(['school_id' => SOCIAL_SCHOOL, 'class_id' => SOCIAL_CLASS, 'year_is_current' => false]);

    $this->double->plan(['school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => ['actor_ids' => [], 'complete' => true]]]]);
    expect($this->audience->classTeacherUserIds(SOCIAL_CLASS))->toBe([])
        ->and($this->audience->schoolStaffUserIds(SOCIAL_SCHOOL))->toBe([])
        ->and($this->scopes)->toBe([SOCIAL_SCHOOL, null, SOCIAL_SCHOOL, null, null, SOCIAL_SCHOOL]);
});

it('fails closed when the school owner does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['school.audience.resolve' => ['scenario' => $scenario, ...$extra]]);

    try {
        $this->audience->classStudentIds(SOCIAL_CLASS, false);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('school')->and($e->operation)->toBe('community.school.school_audience.class_student_ids');
    }
})->with([
    'unavailable' => ['unavailable', []],
    'reject' => ['reject', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
]);

it('reports a class the school does not answer for as not found', function (): void {
    $this->double->plan(['school.structure.read' => ['scenario' => 'not_found']]);

    expect(fn () => $this->audience->classArchiveFacts(SOCIAL_CLASS))->toThrow(ModelNotFoundException::class);
});

it('treats an omitted foreign or missing class as not found', function (): void {
    $this->double->plan(['school.structure.read' => ['scenario' => 'success', 'data' => ['result' => [
        'school' => null, 'classes' => [], 'academic_year' => null, 'max_active_grade' => null,
    ]]]]);

    expect(fn () => $this->audience->classArchiveFacts(SOCIAL_CLASS))->toThrow(ModelNotFoundException::class);
});

it('refuses an incomplete audience instead of returning partial recipient ids', function (): void {
    $this->double->plan(['school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => [
        'actor_ids' => [SOCIAL_STUDENT], 'complete' => false,
    ]]]]);

    expect(fn () => $this->audience->classStudentIds(SOCIAL_CLASS, false))->toThrow(CapabilityUnavailable::class);
});
