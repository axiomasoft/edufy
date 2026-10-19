<?php

declare(strict_types=1);

use Clubs\Application\Ports\School\StudentLessonReadState;
use Clubs\Infrastructure\Clients\School\HttpStudentLessonReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** School consumer adapter against the school contract double (component result, not integration). */
const CLUBS_SCHOOL = '01920000-0000-7000-8000-0000000009a1';
const CLUBS_A = '01920000-0000-7000-8000-0000000009b1';
const CLUBS_B = '01920000-0000-7000-8000-0000000009b2';
const CLUBS_C = '01920000-0000-7000-8000-0000000009b3';

function clubsSchoolContracts(): string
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
    $catalog = new ContractCatalog(clubsSchoolContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'academy',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/clubs-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->reader = new HttpStudentLessonReader(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        fn (string $school, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]));
    $this->from = new DateTimeImmutable('2026-10-12T12:00:00+00:00');
    $this->to = new DateTimeImmutable('2026-10-12T13:00:00+00:00');
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps lessons, not_applicable and an unanswered student to unavailable', function (): void {
    $this->double->plan(['school.student_lesson_reader.for_interval' => ['scenario' => 'success', 'data' => ['result' => [
        ['student_id' => CLUBS_A, 'state' => 'complete', 'reason' => null, 'lessons' => [['class_subject_id' => CLUBS_SCHOOL, 'session_id' => null,
            'starts_at' => '2026-10-12T12:10:00+00:00', 'ends_at' => '2026-10-12T12:55:00+00:00']]],
        ['student_id' => CLUBS_B, 'state' => 'not_applicable', 'reason' => 'not_enrolled', 'lessons' => []],
    ]]]]);

    $r = $this->reader->forInterval(CLUBS_SCHOOL, [CLUBS_A, CLUBS_B, CLUBS_C], $this->from, $this->to);
    expect($r[CLUBS_A]->state)->toBe(StudentLessonReadState::Complete)->and($r[CLUBS_A]->lessons)->toHaveCount(1)
        ->and($r[CLUBS_B]->state)->toBe(StudentLessonReadState::NotApplicable)
        ->and($r[CLUBS_C]->state)->toBe(StudentLessonReadState::Unavailable)->and($r[CLUBS_C]->reason)->toBe('not_answered');
});

it('fails closed when the school does not answer', function (string $scenario): void {
    $this->double->plan(['school.student_lesson_reader.for_interval' => ['scenario' => $scenario]]);

    expect(fn () => $this->reader->forInterval(CLUBS_SCHOOL, [CLUBS_A], $this->from, $this->to))->toThrow(CapabilityUnavailable::class);
})->with(['unavailable', 'reject']);
