<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CallerIdentity;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Infrastructure\Clients\HttpObjectPermission;
use Files\Presentation\Internal\FilesHandlers;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * D21 Files bridge for school.visibility.check, through the real HttpObjectPermission, the real WireClient and the real
 * HTTP transport into a school owner endpoint running the REAL WireKernel (bearer, request and response schemas). Only the
 * owner's decision is scripted (by account and purpose, as the Clubs handler decides); everything Files sends is recorded.
 */
final class ClubVisibilityBridgeTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string CLUB = 'Clubs\\Domain\\Models\\ClubStaffVerification';

    public const string APPLICANT = '01920000-0000-7000-8000-0000000000a1';

    public const string REVIEWER = '01920000-0000-7000-8000-0000000000a2';

    private const string SCHOOL = '01920000-0000-7000-8000-0000000000b1';

    private const string OBJECT = '01920000-0000-7000-8000-0000000000c1';

    /** @var resource|null */
    private $server = null;

    private string $state;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = sys_get_temp_dir().'/club-owner-'.Str::uuid();
        mkdir($this->state, 0o700, true);
        $secret = bin2hex(random_bytes(24));
        $port = 0;
        for ($attempt = 0; $attempt < 5 && $this->server === null; $attempt++) {
            $port = random_int(20000, 60000);
            $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Fixtures/club-owner-router.php'], [0 => ['pipe', 'r'], 1 => ['file', $this->state.'/server.log', 'a'], 2 => ['file', $this->state.'/server.log', 'a']], $pipes, null, [
                'CV_AUTOLOAD' => rtrim((string) getenv('EDUFY_TEST_APP'), '/').'/vendor/autoload.php', 'CV_CONTRACTS' => dirname(base_path(), 2).'/contracts',
                'CV_STATE' => $this->state, 'CV_SHA256' => hash('sha256', $secret), 'PATH' => (string) getenv('PATH'),
            ]);
            for ($i = 0; is_resource($process) && $i < 100; $i++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    $this->server = $process;
                    break;
                }
                usleep(50_000);
            }
            if ($this->server === null && is_resource($process)) {
                proc_terminate($process);
            }
        }
        self::assertNotNull($this->server, 'the school owner endpoint did not start');
        foreach (['FILES_WIRE_SCHOOL_URL' => "http://127.0.0.1:{$port}", 'FILES_WIRE_SCHOOL_CREDENTIAL' => $secret] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        $this->plan(['default' => ['visible' => false, 'revision' => 3], 'answers' => []]);
        $this->app->instance(CanonicalActor::class, new class implements CanonicalActor
        {
            public function accountId(?string $credential): ?string
            {
                return ['applicant-secret' => ClubVisibilityBridgeTest::APPLICANT, 'reviewer-secret' => ClubVisibilityBridgeTest::REVIEWER][$credential] ?? null;
            }
        });
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            $status = proc_get_status($this->server);
            @exec('pkill -TERM -P '.(int) $status['pid']);
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        foreach (glob($this->state.'/*') ?: [] as $path) {
            is_dir($path) ? array_map('unlink', glob($path.'/*') ?: []) : unlink($path);
            is_dir($path) && rmdir($path);
        }
        rmdir($this->state);
        parent::tearDown();
    }

    /** @param array<string, mixed> $plan */
    private function plan(array $plan): void
    {
        file_put_contents($this->state.'/plan.json', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    /** @return list<array{scope: array<string, mixed>, payload: array<string, mixed>, expected_revision: ?int}> */
    private function calls(): array
    {
        $file = $this->state.'/calls.jsonl';

        return is_file($file) ? array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", (string) file_get_contents($file))))) : [];
    }

    private function permission(): ObjectPermission
    {
        $permission = $this->app->make(ObjectPermission::class);
        self::assertInstanceOf(HttpObjectPermission::class, $permission);

        return $permission;
    }

    private function allows(string $type, ?string $scope, string $purpose, ?int $expected, string $account = self::APPLICANT, string $owner = 'school'): bool
    {
        return $this->permission()->allows($owner, $type, self::OBJECT, $account, $scope, $purpose, $expected);
    }

    public function test_the_expected_revision_is_compared_exactly_and_never_sent_to_the_owner(): void
    {
        $this->plan(['default' => ['visible' => false, 'revision' => 1], 'answers' => [self::APPLICANT => ['downloads.authorize' => ['visible' => true, 'revision' => 7]]]]);

        self::assertTrue($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 7), 'exact match');
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 6), 'older expected revision');
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 8), 'newer expected revision');
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 0), 'zero is not a wildcard');
        self::assertTrue($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', null), 'no expectation: the owner answer alone decides');
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', null, self::REVIEWER), 'an invisible object is denied whatever the revision');

        $calls = $this->calls();
        self::assertCount(6, $calls);
        foreach ($calls as $call) {
            self::assertSame(['type' => 'school', 'owner' => 'school', 'id' => self::SCHOOL, 'purpose' => 'downloads.authorize'], $call['scope']);
            self::assertSame(self::CLUB, $call['payload']['object_type'], 'the exact discriminator, no alias');
            self::assertSame(self::OBJECT, $call['payload']['object_id']);
            self::assertNull($call['expected_revision'], 'the expected revision stays in Files');
        }
        self::assertSame(self::REVIEWER, $calls[5]['payload']['account_id']);
    }

    public function test_an_owner_answer_without_the_integer_revision_fails_closed(): void
    {
        $this->plan(['legacy_without_revision' => true]);

        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', null), 'visible but unversioned');
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 1));
        self::assertFalse($this->allows(self::CLUB, null, 'downloads.authorize', null), 'platform scope too');
        self::assertSame([], $this->calls(), 'the unversioned owner is the raw test answer, the recorder handler never ran');
    }

    public function test_platform_clubs_use_a_platform_scope_for_the_exact_discriminator_only(): void
    {
        $this->plan(['default' => ['visible' => true, 'revision' => 4], 'answers' => []]);

        self::assertTrue($this->allows(self::CLUB, null, 'downloads.authorize', 4));
        self::assertTrue($this->allows(self::CLUB, '', 'attach_file.attach', null));
        self::assertFalse($this->allows(self::CLUB, null, 'downloads.authorize', 5), 'platform objects compare the revision exactly as well');
        $calls = $this->calls();
        self::assertCount(3, $calls);
        foreach ($calls as $call) {
            self::assertSame(['type' => 'platform', 'owner' => 'school', 'id' => null], array_diff_key($call['scope'], ['purpose' => 1]));
        }
        self::assertSame('attach_file.attach', $calls[1]['scope']['purpose']);

        // No other school object, alias, or owner gets a scope-less answer: denied before any call.
        foreach ([['submission', null], ['submission', ''], ['club_staff_verification', null], ['Clubs\\Domain\\Models\\Club', null], [strtolower(self::CLUB), null]] as [$type, $scope]) {
            self::assertFalse($this->allows($type, $scope, 'downloads.authorize', null), (string) $type);
        }
        self::assertFalse($this->allows(self::CLUB, null, 'downloads.authorize', null, owner: 'government'));
        self::assertCount(3, $this->calls(), 'no further owner call was made');
    }

    public function test_other_school_objects_keep_their_school_scope_routing_and_revision_rule(): void
    {
        $this->plan(['default' => ['visible' => true, 'revision' => 2], 'answers' => []]);

        self::assertTrue($this->allows('submission', self::SCHOOL, 'downloads.authorize', null));
        self::assertTrue($this->allows('submission', self::SCHOOL, 'downloads.authorize', 2));
        self::assertFalse($this->allows('submission', self::SCHOOL, 'downloads.authorize', 3));
        foreach ($this->calls() as $call) {
            self::assertSame(['type' => 'school', 'owner' => 'school', 'id' => self::SCHOOL, 'purpose' => 'downloads.authorize'], $call['scope']);
            self::assertSame('submission', $call['payload']['object_type']);
        }
    }

    public function test_the_publish_purpose_reaches_the_owner_unchanged_and_is_not_granted_by_the_bridge(): void
    {
        $this->plan(['default' => ['visible' => false, 'revision' => 4], 'answers' => [self::APPLICANT => ['downloads.authorize' => ['visible' => true, 'revision' => 4]]]]);

        self::assertTrue($this->allows(self::CLUB, self::SCHOOL, 'downloads.authorize', 4));
        self::assertFalse($this->allows(self::CLUB, self::SCHOOL, 'publish_file.publish', 4));
        self::assertSame('publish_file.publish', $this->calls()[1]['scope']['purpose']);
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function mutations(): array
    {
        $file = '01920000-0000-7000-8000-0000000000d1';

        return [
            'attach' => ['files.attach_file.attach', 'attach_file.attach', ['file_id' => $file, 'attachable_type' => self::CLUB, 'attachable_id' => self::OBJECT]],
            'prepare' => ['files.attachments.prepare', 'attachments.prepare', ['target_type' => self::CLUB, 'target_id' => self::OBJECT, 'file_version_ids' => [$file]]],
            'replace' => ['files.replace_attachments.replace', 'replace_attachments.replace', ['attachable_type' => self::CLUB, 'attachable_id' => self::OBJECT, 'file_ids' => [$file]]],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function command(string $operation, array $payload, string $label, string $credential, ?int $expected, ?string $scope = self::SCHOOL): OperationRequest
    {
        $contracts = new ContractCatalog(dirname(base_path(), 2).'/contracts');

        return new OperationRequest(
            $contracts->operation($operation), new CallerIdentity('school', 'school', [$operation]), (string) Str::uuid7(), (string) Str::uuid7(), null, $credential,
            ['type' => $scope === null ? 'platform' : 'school', 'owner' => 'files', 'id' => $scope, 'purpose' => $label], $expected, null, $payload,
        );
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('mutations')]
    public function test_a_reviewer_cannot_attach_prepare_or_replace_even_without_an_expected_revision(string $operation, string $purpose, array $payload): void
    {
        $reviewer = ['downloads.authorize' => ['visible' => true, 'revision' => 5], $purpose => ['visible' => false, 'revision' => 5]];
        $applicant = ['downloads.authorize' => ['visible' => true, 'revision' => 5], $purpose => ['visible' => true, 'revision' => 5]];
        $this->plan(['default' => ['visible' => false, 'revision' => 5], 'answers' => [self::REVIEWER => $reviewer, self::APPLICANT => $applicant]]);
        $handlers = $this->app->make(FilesHandlers::class);

        // The caller labels the command with the reviewer's view purpose: Files asks the owner as the operation itself.
        foreach (['downloads.authorize', $purpose] as $label) {
            try {
                $handlers->authorizeCommand($this->command($operation, $payload, $label, 'reviewer-secret', null));
                self::fail('a reviewer must not pass the command authorization');
            } catch (WireException $error) {
                self::assertSame(ErrorCode::Forbidden, $error->error);
            }
        }
        $reviewerCalls = $this->calls();
        self::assertCount(2, $reviewerCalls);
        foreach ($reviewerCalls as $call) {
            self::assertSame($purpose, $call['scope']['purpose'], 'the owner is asked the attach purpose, never the caller label');
            self::assertSame(self::REVIEWER, $call['payload']['account_id']);
        }

        $binding = $handlers->authorizeCommand($this->command($operation, $payload, 'downloads.authorize', 'applicant-secret', null));
        self::assertSame('actor:'.self::APPLICANT, $binding);
        self::assertSame($purpose, $this->calls()[2]['scope']['purpose']);
    }

    public function test_a_stale_expected_revision_authorizes_the_actor_but_forbids_the_mutation(): void
    {
        $payload = ['file_id' => '01920000-0000-7000-8000-0000000000d1', 'attachable_type' => self::CLUB, 'attachable_id' => self::OBJECT];
        $this->plan(['default' => ['visible' => true, 'revision' => 5], 'answers' => []]);
        $handlers = $this->app->make(FilesHandlers::class);

        $stale = $this->command('files.attach_file.attach', $payload, 'attach_file.attach', 'applicant-secret', 4);
        self::assertSame('actor:'.self::APPLICANT, $handlers->authorizeCommand($stale));
        try {
            $handlers->attach($stale);
            self::fail('an attach against a stale object revision must be forbidden');
        } catch (WireException $error) {
            self::assertSame(ErrorCode::Forbidden, $error->error);
        }
        // The second owner call of the same command carried the same purpose and no expectation.
        $calls = $this->calls();
        self::assertCount(2, $calls);
        self::assertSame([null, null], array_column($calls, 'expected_revision'));
    }

    public function test_a_platform_command_reaches_the_owner_as_a_platform_scope(): void
    {
        $this->plan(['default' => ['visible' => true, 'revision' => 2], 'answers' => []]);
        $handlers = $this->app->make(FilesHandlers::class);
        $payload = ['attachable_type' => self::CLUB, 'attachable_id' => self::OBJECT, 'file_ids' => []];

        $handlers->authorizeCommand($this->command('files.replace_attachments.replace', $payload, 'replace_attachments.replace', 'applicant-secret', null, scope: null));
        $call = $this->calls()[0];
        self::assertSame(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'replace_attachments.replace'], $call['scope']);
    }
}
