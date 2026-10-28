<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Showcase\Application\Enrollment\ActivateRequest;
use Showcase\Application\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer(
        $catalog->contractsDir,
        'school',
        'public',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/enrollment-activation-'.bin2hex(random_bytes(4)),
        $autoload,
    ))->start();
    $this->history = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $this->tenant = app(TenantContext::class);
    $this->school = '01920000-0000-7000-8000-000000000511';
    $this->student = '01920000-0000-7000-8000-000000000512';
    $this->actor = '01920000-0000-7000-8000-000000000513';
    $this->classId = '01920000-0000-7000-8000-000000000514';
    $this->order = '01920000-0000-7000-8000-000000000515';
    $this->enrollmentId = '01920000-0000-7000-8000-000000000516';
    $this->classEnrollmentId = '01920000-0000-7000-8000-000000000517';
    $this->client = new WireClient($catalog, $this->double->endpoint(), budgets: ['default' => 0.4, 'sensitive' => 0.4], http: new Client(['handler' => $stack]));
    $this->enrollments = new HttpEnrollmentService($this->client, $this->tenant);
    $this->ownerResult = [
        'enrollment_id' => $this->enrollmentId,
        'student_id' => $this->student,
        'school_id' => $this->school,
        'education_form' => 'full_time',
        'entry_basis' => 'initial',
        'enrolled_at' => '2026-10-22',
        'class_enrollment_id' => $this->classEnrollmentId,
    ];
});

afterEach(function (): void {
    $this->double->stop();
});

function enrollmentActivationContourRequest(): EnrollmentRequest
{
    $test = test();
    $site = Site::factory()->create(['school_id' => $test->school, 'slug' => 'contour-enrollment']);
    $request = EnrollmentRequest::factory()->create([
        'site_id' => $site->id,
        'school_id' => $test->school,
        'status' => EnrollmentRequestStatus::Approved,
        'student_user_id' => $test->student,
    ]);
    if (! $request instanceof EnrollmentRequest) {
        throw new LogicException('Enrollment contour fixture did not create a request.');
    }

    return $request;
}

function enrollmentActivationContourRun(string $scenario = 'success'): void
{
    $test = test();
    $test->double->plan(['school.enrollment.activate' => [
        'scenario' => $scenario,
        'data' => ['result' => $test->ownerResult],
        'delay_ms' => $scenario === 'timeout' ? 1000 : 0,
    ]]);
    $test->tenant->runFor(new TenantKey('school', $test->school), function () use ($test): void {
        $request = enrollmentActivationContourRequest();
        $test->requestId = $request->id;
        app(ActivateRequest::class, ['enrollments' => $test->enrollments, 'writer' => app(ShowcaseWriter::class)])->execute(
            requestId: $request->id,
            studentId: $test->student,
            educationForm: 'full_time',
            enrolledAt: '2026-10-22',
            actorId: $test->actor,
            classId: $test->classId,
            entryOrderId: $test->order,
        );
    });
}

it('finalizes the approved request only after the owner confirms school.enrollment.activate', function (): void {
    enrollmentActivationContourRun();

    $request = test()->tenant->runFor(new TenantKey('school', test()->school), fn () => EnrollmentRequest::query()->findOrFail(test()->requestId));
    expect($request->status)->toBe(EnrollmentRequestStatus::Enrolled)
        ->and($request->enrollment_id)->toBe(test()->enrollmentId)
        ->and(test()->history)->toHaveCount(1);
    $call = test()->history[0]['request'];
    $envelope = json_decode((string) $call->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($call->getUri()->getPath())->toBe('/internal/v1/enrollment/activate')
        ->and($envelope['payload']['student_id'])->toBe(test()->student)
        ->and($envelope['payload']['school_id'])->toBe(test()->school)
        ->and($envelope['scope']['purpose'])->toBe('enrollment.activate');
});

it('leaves the request approved when the owner outcome is unknown', function (string $scenario, string $reason): void {
    expect(fn () => enrollmentActivationContourRun($scenario))->toThrow(CapabilityUnavailable::class, $reason);

    $request = test()->tenant->runFor(new TenantKey('school', test()->school), fn () => EnrollmentRequest::query()->findOrFail(test()->requestId));
    expect($request->status)->toBe(EnrollmentRequestStatus::Approved)
        ->and($request->enrollment_id)->toBeNull()
        ->and(test()->history)->toHaveCount(1);
})->with([
    ['timeout', 'wire:timeout:unknown'],
    ['unavailable', 'wire:unavailable:not_applied'],
]);

it('does not call the owner again after the request is already enrolled', function (): void {
    enrollmentActivationContourRun();

    expect(fn () => test()->tenant->runFor(new TenantKey('school', test()->school), function (): void {
        app(ActivateRequest::class, ['enrollments' => test()->enrollments, 'writer' => app(ShowcaseWriter::class)])->execute(
            requestId: test()->requestId,
            studentId: test()->student,
            educationForm: 'full_time',
            enrolledAt: '2026-10-22',
            actorId: test()->actor,
            classId: test()->classId,
            entryOrderId: test()->order,
        );
    }))->toThrow(LogicException::class, 'Only approved enrollment requests can be activated.')
        ->and(test()->history)->toHaveCount(1);
});
