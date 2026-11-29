<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Showcase\Application\News\PublicNewsReader;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Domain\Events\SocialDriverUnavailable;
use Showcase\Infrastructure\Clients\Community\HttpPublicPosts;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->tenant = app(TenantContext::class);
    $this->school = '01920000-0000-7000-8000-000000000501';
    $this->student = '01920000-0000-7000-8000-000000000502';
    $this->actor = '01920000-0000-7000-8000-000000000503';
    $this->classId = '01920000-0000-7000-8000-000000000504';
    $this->order = '01920000-0000-7000-8000-000000000505';
    $this->foreign = '01920000-0000-7000-8000-000000000506';
    $this->enrollmentId = '01920000-0000-7000-8000-000000000507';
    $this->classEnrollmentId = '01920000-0000-7000-8000-000000000508';
    $this->schoolHistory = [];
    $this->communityHistory = [];
    $this->afterCommunityReply = null;
    foreach (['school', 'community'] as $owner) {
        $this->{$owner.'Double'} = (new DoubleServer($catalog->contractsDir, $owner, 'public',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/showcase-owner-'.$owner.'-'.bin2hex(random_bytes(4)), $autoload))->start();
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->{$owner.'History'}));
        if ($owner === 'community') {
            $stack->push(Middleware::mapResponse(function ($response) {
                if ($this->afterCommunityReply !== null) {
                    ($this->afterCommunityReply)();
                }

                return $response;
            }));
        }
        $this->{$owner.'Client'} = new WireClient($catalog, $this->{$owner.'Double'}->endpoint(),
            budgets: ['default' => 1.0, 'sensitive' => 1.0], http: new Client(['handler' => $stack]));
    }
    $this->enrollments = new HttpEnrollmentService($this->schoolClient, $this->tenant);
    $this->posts = new HttpPublicPosts($this->communityClient, $this->tenant);
    $this->enrollment = [
        'enrollment_id' => $this->enrollmentId, 'student_id' => $this->student, 'school_id' => $this->school,
        'education_form' => 'full_time', 'entry_basis' => 'admission', 'enrolled_at' => '2026-10-22',
        'class_enrollment_id' => $this->classEnrollmentId,
    ];
    $this->planEnrollment = function (array $data, string $scenario = 'success'): void {
        $this->schoolDouble->plan(['school.enrollment.activate' => [
            'scenario' => $scenario, 'data' => ['result' => $data], 'delay_ms' => 1500,
        ]]);
    };
    $this->planPosts = function (array $data, string $scenario = 'success'): void {
        $this->communityDouble->plan(['community.public_posts.read' => [
            'scenario' => $scenario, 'data' => ['result' => $data], 'delay_ms' => 1500,
        ]]);
    };
    $this->activate = fn (?string $operationId = null) => $this->tenant->runFor(new TenantKey('school', $this->school),
        fn () => $this->enrollments->activate($this->student, $this->school, 'full_time', '2026-10-22', $this->actor, $this->classId, $this->order, $operationId));
    $this->inSchool = fn (Closure $call) => $this->tenant->runFor(new TenantKey('school', $this->school), $call);
    $this->publicPost = ['ref' => 'news-ref-1', 'body' => 'Public news', 'status' => 'published'];
    $this->savedOwnerEnv = [];
    foreach (['SCHOOL', 'COMMUNITY'] as $owner) {
        foreach (['URL', 'CREDENTIAL'] as $suffix) {
            $name = 'PUBLIC_'.$owner.'_'.$suffix;
            $this->savedOwnerEnv[$name] = getenv($name);
        }
    }
});

afterEach(function (): void {
    $this->schoolDouble->stop();
    $this->communityDouble->stop();
    foreach ($this->savedOwnerEnv as $name => $value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
});

it('activates through the accepted command preserving every input and owner DTO field', function (bool $withClass): void {
    if (! $withClass) {
        $this->classId = null;
        $this->order = null;
        $this->enrollment['class_enrollment_id'] = null;
    }
    ($this->planEnrollment)($this->enrollment);
    $data = ($this->activate)();
    expect($data->enrollmentId)->toBe($this->enrollmentId)->and($data->studentId)->toBe($this->student)
        ->and($data->schoolId)->toBe($this->school)->and($data->educationForm)->toBe('full_time')
        ->and($data->entryBasis)->toBe('admission')->and($data->enrolledAt)->toBe('2026-10-22')
        ->and($data->classEnrollmentId)->toBe($this->enrollment['class_enrollment_id'])->and($this->schoolHistory)->toHaveCount(1);
    $request = $this->schoolHistory[0]['request'];
    $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($request->getUri()->getPath())->toBe('/internal/v1/enrollment/activate')
        ->and($envelope['payload'])->toBe([
            'student_id' => $this->student, 'school_id' => $this->school, 'education_form' => 'full_time',
            'enrolled_at' => '2026-10-22', 'actor_id' => $this->actor, 'class_id' => $this->classId, 'entry_order_id' => $this->order,
        ])->and($envelope['scope'])->toBe([
            'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'enrollment.activate',
        ])->and($envelope['operation_id'])->toMatch('/^[a-f0-9-]{36}$/')
        ->and($envelope['correlation_id'])->toBe($request->getHeaderLine('X-Correlation-Id'))
        ->and($envelope['expected_revision'])->toBeNull()->and($envelope['actor_credential'])->toBeNull();
})->with([true, false]);

it('uses a retained command context for an explicit idempotent replay', function (): void {
    $context = new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'enrollment.activate',
    ], causationId: CallContext::uuid(), reason: 'approved enrollment request');
    $this->enrollments = new HttpEnrollmentService($this->schoolClient, $this->tenant, fn () => $context);
    ($this->planEnrollment)($this->enrollment);
    expect(($this->activate)()->enrollmentId)->toBe($this->enrollmentId);
    ($this->planEnrollment)(array_replace($this->enrollment, ['enrollment_id' => $this->foreign]));
    expect(($this->activate)()->enrollmentId)->toBe($this->enrollmentId)->and($this->schoolHistory)->toHaveCount(2)
        ->and($this->schoolHistory[1]['response']->getHeaderLine('Edufy-Idempotent-Replay'))->toBe('true');
    $first = json_decode((string) $this->schoolHistory[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $second = json_decode((string) $this->schoolHistory[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($second)->toBe($first)->and($second['operation_id'])->toBe($context->operationId)
        ->and($second['causation_id'])->toBe($context->causationId)->and($second['reason'])->toBe($context->reason);
});

it('uses a supplied operation id in the default command context', function (): void {
    $operationId = CallContext::uuid();
    ($this->planEnrollment)($this->enrollment);

    expect(($this->activate)($operationId)->enrollmentId)->toBe($this->enrollmentId)
        ->and($this->schoolHistory)->toHaveCount(1);
    $envelope = json_decode((string) $this->schoolHistory[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($envelope['operation_id'])->toBe($operationId);
});

it('rejects an invalid activation operation id before IO', function (): void {
    expect(fn () => ($this->activate)('invalid-operation-id'))
        ->toThrow(CapabilityUnavailable::class, 'wire:invalid:not_applied')
        ->and($this->schoolHistory)->toBe([]);
});

it('rejects a context factory that replaces the retained operation id before IO', function (): void {
    $operationId = CallContext::uuid();
    $this->enrollments = new HttpEnrollmentService(
        $this->schoolClient,
        $this->tenant,
        function (string $schoolId, ?string $retainedId) use ($operationId): CallContext {
            expect($schoolId)->toBe($this->school)->and($retainedId)->toBe($operationId);

            return new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'enrollment.activate',
            ]);
        },
    );

    expect(fn () => ($this->activate)($operationId))
        ->toThrow(CapabilityUnavailable::class, 'wire:operation_mismatch:not_applied')
        ->and($this->schoolHistory)->toBe([]);
});

it('does not turn a failed activation or unknown outcome into success or retry', function (string $scenario, string $reason): void {
    ($this->planEnrollment)($this->enrollment, $scenario);
    expect($this->activate)->toThrow(CapabilityUnavailable::class, $reason)->and($this->schoolHistory)->toHaveCount(1);
})->with([
    ['reject', 'wire:invalid:not_applied'], ['unavailable', 'wire:unavailable:not_applied'],
    ['stale', 'wire:stale_revision:not_applied'], ['timeout', 'wire:timeout:unknown'],
]);

it('rejects malformed or unconfirmed enrollment answers', function (string $kind): void {
    if ($kind === 'missing') {
        unset($this->enrollment['entry_basis']);
    } else {
        $this->enrollment[$kind] = match ($kind) {
            'student_id', 'school_id' => $this->foreign,
            'class_enrollment_id' => null,
            default => '',
        };
    }
    ($this->planEnrollment)($this->enrollment);
    expect($this->activate)->toThrow(CapabilityUnavailable::class)->and($this->schoolHistory)->toHaveCount(1);
})->with(['missing', 'enrollment_id', 'student_id', 'school_id', 'education_form', 'enrolled_at', 'entry_basis', 'class_enrollment_id']);

it('refuses empty activation identifiers before IO', function (string $key): void {
    $this->{$key} = '';
    expect($this->activate)->toThrow($key === 'school' ? LogicException::class : CapabilityUnavailable::class)
        ->and($this->schoolHistory)->toBe([]);
})->with(['school', 'student', 'actor', 'classId', 'order']);

it('requires the exact school tenant for enrollment and news before IO', function (string $kind): void {
    $key = match ($kind) {
        'platform' => TenantKey::platform(), 'person' => new TenantKey('person', $this->actor),
        default => new TenantKey('school', $this->foreign),
    };
    foreach ([fn () => $this->enrollments->activate($this->student, $this->school, 'full_time', '2026-10-22', $this->actor),
        fn () => $this->posts->newsPostRefs($this->school)] as $call) {
        expect(fn () => $this->tenant->runFor($key, $call))->toThrow(LogicException::class);
    }
    expect($this->schoolHistory)->toBe([])->and($this->communityHistory)->toBe([]);
})->with(['school', 'platform', 'person']);

it('reads fresh owner-confirmed public refs and bodies in the explicit school scope', function (): void {
    ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => [$this->publicPost]]);
    expect(($this->inSchool)(fn () => $this->posts->hydrate(['news-ref-1', 'private-ref'], $this->actor)))
        ->toBe([$this->publicPost])->and($this->communityHistory)->toHaveCount(1);
    $request = $this->communityHistory[0]['request'];
    $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($request->getUri()->getPath())->toBe('/internal/v1/public-posts/read')
        ->and($envelope['payload'])->toBe(['school_id' => $this->school, 'post_refs' => ['news-ref-1', 'private-ref'], 'viewer_id' => $this->actor])
        ->and($envelope['scope'])->toBe(['type' => 'school', 'owner' => 'community', 'id' => $this->school, 'purpose' => 'public_posts.read'])
        ->and(array_key_exists('expected_revision', $envelope))->toBeFalse();
    ($this->planPosts)(['refs' => [], 'posts' => []]);
    expect(($this->inSchool)(fn () => $this->posts->hydrate(['news-ref-1'], $this->actor)))->toBe([])
        ->and($this->communityHistory)->toHaveCount(2);
});

it('uses the same owner query for refs and school news preserving order', function (bool $news): void {
    ($this->planPosts)(['refs' => ['newer', 'older'], 'posts' => []]);
    $refs = ($this->inSchool)(fn () => $news ? $this->posts->newsPostRefs($this->school) : $this->posts->publicPostRefs(['older', 'newer', 'private']));
    expect($refs)->toBe(['newer', 'older'])->and($this->communityHistory)->toHaveCount(1);
    $envelope = json_decode((string) $this->communityHistory[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($envelope['payload'])->toBe(['school_id' => $this->school, 'post_refs' => $news ? [] : ['older', 'newer', 'private'], 'viewer_id' => null]);
})->with([true, false]);

it('keeps explicit empty selections empty without invoking the school news selector', function (): void {
    expect(($this->inSchool)(fn () => $this->posts->hydrate([], $this->actor)))->toBe([])
        ->and(($this->inSchool)(fn () => $this->posts->publicPostRefs([])))->toBe([])
        ->and($this->communityHistory)->toBe([]);
});

it('batches two hundred refs into one call and rejects oversized or empty ref values before IO', function (): void {
    $refs = array_map(fn ($n) => 'ref-'.$n, range(1, 200));
    ($this->planPosts)(['refs' => $refs, 'posts' => []]);
    expect(($this->inSchool)(fn () => $this->posts->publicPostRefs($refs)))->toBe($refs)
        ->and($this->communityHistory)->toHaveCount(1);
    foreach ([array_merge($refs, ['ref-201']), ['']] as $invalid) {
        expect(fn () => ($this->inSchool)(fn () => $this->posts->publicPostRefs($invalid)))->toThrow(CapabilityUnavailable::class);
    }
    expect($this->communityHistory)->toHaveCount(1);
});

it('distinguishes an explicit platform selection from missing or unsupported tenants', function (): void {
    ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => []]);
    expect($this->tenant->runFor(TenantKey::platform(), fn () => $this->posts->publicPostRefs(['news-ref-1'])))->toBe(['news-ref-1']);
    $envelope = json_decode((string) $this->communityHistory[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($envelope['payload']['school_id'])->toBeNull()->and($envelope['scope'])->toBe([
        'type' => 'platform', 'owner' => 'community', 'id' => null, 'purpose' => 'public_posts.read',
    ]);
    $this->tenant->clear();
    expect(fn () => $this->posts->publicPostRefs(['news-ref-1']))->toThrow(LogicException::class);
    expect(fn () => $this->tenant->runFor(new TenantKey('person', $this->actor), fn () => $this->posts->hydrate(['news-ref-1'], $this->actor)))
        ->toThrow(LogicException::class)->and($this->communityHistory)->toHaveCount(1);
});

it('denies malformed bodies and posts without current public confirmation', function (string $kind): void {
    $data = ['refs' => ['news-ref-1'], 'posts' => [$this->publicPost]];
    match ($kind) {
        'unconfirmed' => $data['refs'] = [],
        'unsolicited' => $data['refs'] = ['foreign-ref'],
        'hidden' => $data['posts'][0]['status'] = 'hidden',
        'malformed' => $data['posts'][0]['body'] = ['bad'],
        'missing' => $data = ['refs' => ['news-ref-1']],
    };
    ($this->planPosts)($data);
    expect(fn () => ($this->inSchool)(fn () => $this->posts->hydrate(['news-ref-1'], $this->actor)))
        ->toThrow(CapabilityUnavailable::class)->and($this->communityHistory)->toHaveCount(1);
})->with(['unconfirmed', 'unsolicited', 'hidden', 'malformed', 'missing']);

it('denies bodies in a refs-only answer and invalid viewer identifiers', function (): void {
    ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => [$this->publicPost]]);
    expect(fn () => ($this->inSchool)(fn () => $this->posts->publicPostRefs(['news-ref-1'])))->toThrow(CapabilityUnavailable::class);
    expect(fn () => ($this->inSchool)(fn () => $this->posts->hydrate(['news-ref-1'], '')))->toThrow(CapabilityUnavailable::class)
        ->and($this->communityHistory)->toHaveCount(1);
});

it('fails closed for every public post read surface on owner failure without retries', function (string $surface, string $scenario): void {
    ($this->planPosts)(['refs' => [], 'posts' => []], $scenario);
    $read = fn () => ($this->inSchool)(fn () => match ($surface) {
        'hydrate' => $this->posts->hydrate(['news-ref-1'], $this->actor),
        'refs' => $this->posts->publicPostRefs(['news-ref-1']),
        'news' => $this->posts->newsPostRefs($this->school),
    });
    expect($read)->toThrow(CapabilityUnavailable::class, $scenario === 'timeout' ? 'wire:timeout:unknown'
        : ($scenario === 'reject' ? 'wire:invalid:not_applied' : 'wire:unavailable:not_applied'))
        ->and($this->communityHistory)->toHaveCount(1);
})->with(['hydrate', 'refs', 'news'])->with(['reject', 'unavailable', 'timeout']);

it('preserves public news hydration and the empty-news short circuit through real owner reads', function (bool $hasNews): void {
    ($this->planPosts)(['refs' => $hasNews ? ['news-ref-1'] : [], 'posts' => []]);
    $this->afterCommunityReply = function (): void {
        ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => [$this->publicPost]]);
    };
    app()->instance(NewsFeed::class, $this->posts);
    $events = Mockery::mock(EventBus::class);
    $events->shouldNotReceive('publish');
    $reader = new PublicNewsReader($this->posts, $events, app(EventRegistry::class), $this->tenant);
    expect($reader->forSchool($this->school))->toBe($hasNews ? [$this->publicPost] : [])
        ->and($this->communityHistory)->toHaveCount($hasNews ? 2 : 1);
    if ($hasNews) {
        $envelope = json_decode((string) $this->communityHistory[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($envelope['payload']['viewer_id'])->toBe('00000000-0000-4000-8000-000000000000');
    }
})->with([true, false]);

it('keeps the empty news and diagnostic event behavior for feed and hydration failures', function (string $stage): void {
    ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => []], $stage === 'feed' ? 'unavailable' : 'success');
    if ($stage === 'hydrate') {
        $this->afterCommunityReply = function (): void {
            ($this->planPosts)(['refs' => [], 'posts' => []], 'unavailable');
        };
    }
    app()->instance(NewsFeed::class, $this->posts);
    $events = Mockery::mock(EventBus::class);
    $events->shouldReceive('publish')->once()->with(Mockery::on(fn ($event) => $event instanceof SocialDriverUnavailable
        && $event->schoolId === $this->school && $event->jsonSerialize()['payload'] === ['school_id' => $this->school]));
    $reader = new PublicNewsReader($this->posts, $events, app(EventRegistry::class), $this->tenant);
    expect($reader->forSchool($this->school))->toBe([])->and($this->communityHistory)->toHaveCount($stage === 'feed' ? 1 : 2);
})->with(['feed', 'hydrate']);

it('binds both owners through configured HTTP adapters and refuses missing configuration', function (): void {
    ($this->planEnrollment)($this->enrollment);
    ($this->planPosts)(['refs' => ['news-ref-1'], 'posts' => []]);
    foreach (['school', 'community'] as $owner) {
        $endpoint = $this->{$owner.'Double'}->endpoint();
        putenv('PUBLIC_'.strtoupper($owner).'_URL='.$endpoint->baseUrl);
        putenv('PUBLIC_'.strtoupper($owner).'_CREDENTIAL='.substr($endpoint->authorization(), strlen('Bearer ')));
    }
    $this->enrollments = app(EnrollmentService::class);
    expect($this->enrollments)->toBeInstanceOf(HttpEnrollmentService::class)->and(($this->activate)()->enrollmentId)->toBe($this->enrollmentId);
    foreach ([SocialPort::class, NewsFeed::class] as $port) {
        expect(app($port))->toBeInstanceOf(HttpPublicPosts::class);
    }
    expect(($this->inSchool)(fn () => app(NewsFeed::class)->newsPostRefs($this->school)))->toBe(['news-ref-1']);
    foreach (['SCHOOL' => [EnrollmentService::class], 'COMMUNITY' => [SocialPort::class, NewsFeed::class]] as $owner => $ports) {
        putenv('PUBLIC_'.$owner.'_URL');
        putenv('PUBLIC_'.$owner.'_CREDENTIAL');
        foreach ($ports as $port) {
            expect(fn () => app($port))->toThrow(CapabilityUnavailable::class, 'wire:unconfigured');
        }
    }
});

it('fails closed after an owner connection is lost without resending commands or queries', function (): void {
    $this->schoolDouble->stop();
    $this->communityDouble->stop();
    expect($this->activate)->toThrow(CapabilityUnavailable::class, 'wire:unavailable:not_applied')
        ->and($this->schoolHistory)->toHaveCount(1);
    expect(fn () => ($this->inSchool)(fn () => $this->posts->hydrate(['news-ref-1'], $this->actor)))
        ->toThrow(CapabilityUnavailable::class, 'wire:unavailable:not_applied')->and($this->communityHistory)->toHaveCount(1);
});
