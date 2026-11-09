<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use Closure;
use ContentStudio\Application\ChatTranscript\HumanAudience;
use DateTimeImmutable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** Explicit external owner response fixture; real wire schemas still validate each request and reply. */
final class MaterialAudienceFixture
{
    public const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    public const SCHOOL = '01920000-0000-7000-8000-000000000001';

    public const CLASS_ID = '01920000-0000-7000-8000-000000000002';

    public int $age = 12;

    public bool $enrolled = true;

    public bool $active = true;

    public bool $student = true;

    public int $principalRevision = 1;

    public string $expires;

    public ?string $failure = null;

    public array $requests = [];

    public ?Closure $onCall = null;

    public function __construct(private readonly ContractCatalog $catalog)
    {
        $this->expires = (new DateTimeImmutable('+1 hour'))->format(DATE_ATOM);
    }

    public function audience(): HumanAudience
    {
        return new HumanAudience($this->client('identity'), $this->client('school'), $this->client('platform'));
    }

    private function client(string $owner): WireClient
    {
        $respond = fn (RequestInterface $request): Response => $this->respond($owner, $request);

        return new WireClient($this->catalog,
            new OwnerEndpoint('content', $owner, 'https://'.$owner.'.example.test', str_repeat('fixture', 8), testing: true),
            http: new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 256, $respond)))]));
    }

    private function respond(string $owner, RequestInterface $request): Response
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Material audience fixture observed owner IO under SQL transaction.');
        }
        $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $op = $this->catalog->byPath($owner, $request->getUri()->getPath())->id;
        $this->requests[] = ['operation' => $op, 'payload' => $envelope['payload'],
            'actor_proof_present' => $envelope['actor_credential'] !== null];
        ($this->onCall ?? static fn () => null)($op);
        if ($this->failure !== null) {
            return new Response($this->failure === 'forbidden' ? 403 : 503, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $envelope['operation_id'], 'correlation_id' => $envelope['correlation_id'],
                'code' => $this->failure, 'retryable' => $this->failure !== 'forbidden', 'outcome' => 'not_applied', 'details' => [],
            ], JSON_THROW_ON_ERROR));
        }
        $result = match ($op) {
            'identity.principals.validate' => ['account_id' => self::ACTOR, 'session_revision' => 1,
                'principal_revision' => $this->principalRevision, 'expires_at' => $this->expires],
            'identity.principal.resolve' => ['accounts' => [['account_id' => self::ACTOR, 'exists' => true,
                'canonical_id' => self::ACTOR, 'history_ids' => [], 'status' => 'active', 'writable' => true,
                'platform_administrator' => false, 'notifiable' => true,
                'age' => ['years' => $this->age, 'band' => '10-13', 'minor' => $this->age < 18]]]],
            'school.actor_context.resolve' => ['actor_id' => self::ACTOR, 'memberships' => [[
                'school_id' => self::SCHOOL, 'student' => $this->student, 'parent' => false, 'staff' => false,
                'staff_verified' => false, 'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
            ]], 'roles' => [], 'decision_version' => 'fixture-1'],
            'school.enrollment.verify' => ['students' => [['student_id' => self::ACTOR,
                'enrolled' => $this->enrolled, 'class_ids' => [self::CLASS_ID]]]],
            'school.structure.read' => ['school' => ['id' => self::SCHOOL, 'timezone' => 'UTC',
                'is_active' => $this->active, 'country_id' => null, 'region_id' => null], 'classes' => [[
                    'id' => self::CLASS_ID, 'school_id' => self::SCHOOL,
                    'academic_year_id' => '01920000-0000-7000-8000-000000000003', 'grade' => 6,
                    'is_active' => true, 'year_is_current' => true,
                ]], 'academic_year' => null, 'max_active_grade' => null],
            'platform.scope_level_registry.active_levels_for' => [
                ['key' => 'platform', 'precedence' => 0, 'carrier_table' => null],
                ['key' => 'school', 'precedence' => 20, 'carrier_table' => 'org_schools'],
                ['key' => 'class', 'precedence' => 30, 'carrier_table' => 'org_classes'],
            ],
            default => throw new LogicException('Unexpected material audience operation '.$op),
        };

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $envelope['operation_id'], 'status' => 'done', 'revision' => null,
            'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR));
    }
}
