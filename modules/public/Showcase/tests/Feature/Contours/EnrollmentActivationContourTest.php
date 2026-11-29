<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\StateMachinePort;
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
use Illuminate\Support\Facades\DB;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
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
    $this->doubleDir = sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/enrollment-activation-'.bin2hex(random_bytes(4));
    $this->double = (new DoubleServer(
        $catalog->contractsDir,
        'school',
        'public',
        $this->doubleDir,
        $autoload,
    ))->start();
    $this->history = [];
    $this->afterOwnerReply = null;
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $stack->push(Middleware::mapRequest(function (RequestInterface $call): RequestInterface {
        $request = EnrollmentRequest::query()->findOrFail($this->requestId);
        $envelope = json_decode((string) $call->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect(DB::transactionLevel())->toBe(0)
            ->and($request->status)->toBe(EnrollmentRequestStatus::Approved)
            ->and($request->activation_operation_id)->toBe($envelope['operation_id']);

        return $call;
    }));
    $stack->push(Middleware::mapResponse(function (ResponseInterface $reply): ResponseInterface {
        if ($this->afterOwnerReply !== null) {
            ($this->afterOwnerReply)();
        }

        return $reply;
    }));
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
    $this->inSchool = fn (Closure $call) => $this->tenant->runFor(new TenantKey('school', $this->school), $call);
    $this->requestId = ($this->inSchool)(function (): string {
        $site = Site::factory()->create(['school_id' => $this->school, 'slug' => 'contour-enrollment']);
        $request = EnrollmentRequest::factory()->create([
            'site_id' => $site->id,
            'school_id' => $this->school,
            'status' => EnrollmentRequestStatus::Approved,
            'student_user_id' => $this->student,
        ]);

        return $request->id;
    });
    $this->plan = fn (string $scenario = 'success') => $this->double->plan(['school.enrollment.activate' => [
        'scenario' => $scenario,
        'data' => ['result' => $this->ownerResult],
        'delay_ms' => $scenario === 'timeout' ? 1000 : 0,
    ]]);
    $this->activate = fn (array $overrides = []) => ($this->inSchool)(fn () => app(
        ActivateRequest::class,
        ['enrollments' => $this->enrollments],
    )->execute(...array_replace([
        'requestId' => $this->requestId,
        'studentId' => $this->student,
        'educationForm' => 'full_time',
        'enrolledAt' => '2026-10-22',
        'actorId' => $this->actor,
        'classId' => $this->classId,
        'entryOrderId' => $this->order,
    ], $overrides)));
    $this->readRequest = fn () => ($this->inSchool)(fn () => EnrollmentRequest::query()->findOrFail($this->requestId));
    $this->envelope = fn (int $index) => json_decode((string) $this->history[$index]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
});

afterEach(function (): void {
    $this->double->stop();
});

it('finalizes the approved request only after the owner confirms school.enrollment.activate', function (): void {
    ($this->plan)();
    ($this->activate)();

    $request = ($this->readRequest)();
    expect($request->status)->toBe(EnrollmentRequestStatus::Enrolled)
        ->and($request->enrollment_id)->toBe($this->enrollmentId)
        ->and($this->history)->toHaveCount(1);
    $call = $this->history[0]['request'];
    $envelope = ($this->envelope)(0);
    expect($call->getUri()->getPath())->toBe('/internal/v1/enrollment/activate')
        ->and($envelope['payload']['student_id'])->toBe($this->student)
        ->and($envelope['payload']['school_id'])->toBe($this->school)
        ->and($envelope['scope']['purpose'])->toBe('enrollment.activate');
});

it('accepts a corrected UUID after rejecting invalid activation input without recording custody', function (string $argument): void {
    ($this->plan)();

    expect(fn () => ($this->activate)([$argument => 'invalid-uuid']))
        ->toThrow(CapabilityUnavailable::class, 'wire:invalid:not_applied');

    $request = ($this->readRequest)();
    expect($request->status)->toBe(EnrollmentRequestStatus::Approved)
        ->and($request->activation_operation_id)->toBeNull()
        ->and($request->activation_input_digest)->toBeNull()
        ->and($request->activation_started_at)->toBeNull()
        ->and($this->history)->toBe([]);

    ($this->activate)();

    $request = ($this->readRequest)();
    expect($request->status)->toBe(EnrollmentRequestStatus::Enrolled)
        ->and($request->enrollment_id)->toBe($this->enrollmentId)
        ->and($this->history)->toHaveCount(1);
})->with(['requestId', 'studentId', 'actorId', 'classId', 'entryOrderId']);

it('retains custody on owner failure and reuses it on retry', function (string $scenario, string $reason): void {
    ($this->plan)($scenario);
    expect($this->activate)->toThrow(CapabilityUnavailable::class, $reason);

    $request = ($this->readRequest)();
    expect($request->status)->toBe(EnrollmentRequestStatus::Approved)
        ->and($request->enrollment_id)->toBeNull()
        ->and($request->activation_operation_id)->toMatch('/^[a-f0-9]{8}-[a-f0-9]{4}-7[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/')
        ->and($request->activation_input_digest)->toMatch('/^[a-f0-9]{64}$/')
        ->and($request->activation_started_at)->not->toBeNull()
        ->and($this->history)->toHaveCount(1);
    $first = ($this->envelope)(0);
    $canonical = $first['payload'];
    ksort($canonical);
    expect($request->activation_input_digest)
        ->toBe(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

    if ($scenario === 'timeout') {
        // Wait until the owner has recorded the originally timed-out command.
        $record = $this->doubleDir.'/idempotency/'.hash('sha256', 'public'."\0".$first['operation_id']).'.json';
        $outcome = null;
        for ($attempt = 0; $attempt < 200; $attempt++) {
            $outcome = json_decode((string) @file_get_contents($record), true);
            if (is_array($outcome)) {
                break;
            }

            usleep(10_000);
        }
        expect($outcome)->toBeArray();
    }

    ($this->plan)();
    ($this->activate)();
    expect($this->history)->toHaveCount(2);
    $second = ($this->envelope)(1);
    $enrolled = ($this->readRequest)();
    expect($first['operation_id'])->toBe($request->activation_operation_id)
        ->and($second['operation_id'])->toBe($request->activation_operation_id)
        ->and($enrolled->activation_operation_id)->toBe($request->activation_operation_id)
        ->and($enrolled->activation_input_digest)->toBe($request->activation_input_digest)
        ->and($enrolled->activation_started_at->equalTo($request->activation_started_at))->toBeTrue()
        ->and($enrolled->status)->toBe(EnrollmentRequestStatus::Enrolled)
        ->and($enrolled->enrollment_id)->toBe($this->enrollmentId);
    if ($scenario === 'timeout') {
        expect($this->history[1]['response']->getHeaderLine('Edufy-Idempotent-Replay'))->toBe('true');
    }
})->with([
    ['timeout', 'wire:timeout:unknown'],
    ['unavailable', 'wire:unavailable:not_applied'],
]);

it('rejects any changed activation argument before a second owner request', function (): void {
    ($this->plan)('timeout');
    expect($this->activate)->toThrow(CapabilityUnavailable::class, 'wire:timeout:unknown');
    ($this->plan)();

    foreach ([
        'studentId' => $this->actor,
        'educationForm' => 'part_time',
        'enrolledAt' => '2026-10-23',
        'actorId' => $this->student,
        'classId' => null,
        'entryOrderId' => null,
    ] as $argument => $value) {
        expect(fn () => ($this->activate)([$argument => $value]))
            ->toThrow(LogicException::class, 'Activation payload conflicts with retained activation custody.');
    }
    expect($this->history)->toHaveCount(1);
});

it('does not finalize when the request is cancelled after the owner reply', function (): void {
    app()->instance(StateMachinePort::class, new class implements StateMachinePort
    {
        public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void
        {
            throw new BadMethodCallException('Unexpected subject registration.');
        }

        public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void
        {
            throw new BadMethodCallException('Unexpected creation edge registration.');
        }

        public function create(string $edge, string $subjectType, array $payload, ?string $actorId = null): string
        {
            throw new BadMethodCallException('Unexpected subject creation.');
        }

        public function fire(string $edge, string $subjectType, string $subjectId, ?string $actorId = null, array $payload = []): string
        {
            expect($edge)->toBe('enrollment.cancel')
                ->and($subjectType)->toBe('enrollment_request');

            $this->writeStatus($subjectId);

            return EnrollmentRequestStatus::Cancelled->value;
        }

        private function writeStatus(string $subjectId): void
        {
            $updated = EnrollmentRequest::query()->whereKey($subjectId)
                ->where('status', EnrollmentRequestStatus::Approved->value)
                ->update(['status' => EnrollmentRequestStatus::Cancelled->value]);

            expect($updated)->toBe(1);
        }
    });
    $this->afterOwnerReply = fn () => ($this->inSchool)(fn () => app(ShowcaseWriter::class)->cancel($this->requestId, $this->actor));
    ($this->plan)();

    expect($this->activate)->toThrow(LogicException::class, 'Enrollment request custody changed before activation finalization.');
    $request = ($this->readRequest)();
    expect($this->history)->toHaveCount(1)
        ->and($request->status)->toBe(EnrollmentRequestStatus::Cancelled)
        ->and($request->enrollment_id)->toBeNull()
        ->and($request->activation_operation_id)->toBe(($this->envelope)(0)['operation_id']);
});

it('accepts an identical finalization already committed by another attempt', function (): void {
    $this->afterOwnerReply = function (): void {
        $request = EnrollmentRequest::query()->findOrFail($this->requestId);
        app(ShowcaseWriter::class)->finalizeActivation(
            requestId: $request->id,
            enrollmentId: $this->enrollmentId,
            actorId: $this->student,
            expectedSchoolId: $this->school,
            expectedOperationId: $request->activation_operation_id,
        );
    };
    ($this->plan)();
    ($this->activate)();

    $request = ($this->readRequest)();
    expect($request->status)->toBe(EnrollmentRequestStatus::Enrolled)
        ->and($request->enrollment_id)->toBe($this->enrollmentId)
        ->and($request->processed_by)->toBe($this->student);
});

it('rejects activation inside an enclosing transaction before allocating custody or calling the owner', function (): void {
    expect(fn () => DB::transaction(fn () => ($this->activate)()))
        ->toThrow(LogicException::class, 'Activation requires no enclosing transaction.');

    $request = ($this->readRequest)();
    expect($this->history)->toBe([])
        ->and($request->activation_operation_id)->toBeNull()
        ->and($request->activation_input_digest)->toBeNull()
        ->and($request->activation_started_at)->toBeNull();
});

it('does not call the owner again after the request is already enrolled', function (): void {
    ($this->plan)();
    ($this->activate)();

    expect($this->activate)->toThrow(LogicException::class, 'Only approved enrollment requests can be activated.')
        ->and($this->history)->toHaveCount(1);
});
