<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Boundary;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Host class authority, actual Identity/School HTTP. Retained channel metadata is a named native-membership fixture. */
final class ClassAuthorizationHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private array $accounts;

    private array $classes;

    private string $school;

    private string $reference;

    private string $schoolSecret;

    private array $savedEnv = [];

    private ?string $productionBasePath = null;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->owners = new OwnerApplications;
        $this->accounts = $this->identity(['action' => 'seed']);
        $identitySecret = bin2hex(random_bytes(24));
        $schoolIdentitySecret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [
            ['caller' => 'community', 'sha256' => hash('sha256', $identitySecret), 'testing' => true,
                'operations' => ['identity.principals.validate', 'identity.principal.resolve', 'identity.guardianship.read']],
            ['caller' => 'school', 'sha256' => hash('sha256', $schoolIdentitySecret), 'testing' => true,
                'operations' => ['identity.principal.resolve', 'identity.guardianship.read']],
        ]);
        $this->school = (string) Str::uuid7();
        $this->classes = $this->schoolOwner(['action' => 'seed']);
        $this->schoolSecret = bin2hex(random_bytes(24));
        $school = $this->owners->serve('school', [
            ['caller' => 'community', 'sha256' => hash('sha256', $this->schoolSecret), 'testing' => true,
                'operations' => ['school.actor_context.resolve', 'school.enrollment.verify', 'school.structure.read', 'school.audience.resolve']],
            ['caller' => 'community', 'sha256' => hash('sha256', $this->schoolSecret.'ungranted'), 'testing' => true,
                'operations' => ['school.structure.read']],
        ], ['SCHOOL_IDENTITY_URL' => $identity, 'SCHOOL_IDENTITY_CREDENTIAL' => $schoolIdentitySecret]);
        foreach (['COMMUNITY_IDENTITY_URL' => $identity, 'COMMUNITY_IDENTITY_CREDENTIAL' => $identitySecret,
            'COMMUNITY_SCHOOL_URL' => $school, 'COMMUNITY_SCHOOL_CREDENTIAL' => $this->schoolSecret,
            'EDUFY_WIRE_CONTRACTS' => dirname(__DIR__, 6).'/contracts'] as $key => $value) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        app()->register(MessengerChatomServiceProvider::class);
        app(PrincipalDirectory::class);
        self::assertFalse(config('chatom.route.enabled'));
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['community.infrastructure.persistence.channelmetastorerepository.findByChatomRef',
            'community.application.gate.messengergate.authorizeConnection', 'community.application.gate.messengergate.checkScope',
            'community.application.gate.messengergate.hasLegitimateAdultChildRelationship', 'community.application.gate.messengergate.actorLinkedToStudentClass',
            'community.application.policies.agegate.check', 'community.application.policies.connectionpolicyresolver.findPolicy',
            'community.application.policies.connectionpolicyresolver.findPlatformPolicy'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'Named class authority component fixture only; production admission remains closed.';
        }
        $temporary = TestResourceGuard::storageRoot().'/class-authority-'.Str::uuid7();
        mkdir($temporary.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $temporary.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->productionBasePath = $this->app->basePath();
        $this->app->setBasePath($temporary);
        $this->reference = (string) Str::uuid7();
        $this->scope(function (): void {
            ChannelMeta::query()->create(['chatom_channel_ref' => $this->reference, 'school_id' => $this->school,
                'kind' => ChannelKind::ClassChannel, 'class_id' => $this->classes['class']]);
            foreach (['teacher', 'parent'] as $role) {
                MessagePolicy::query()->create(['school_id' => $this->school, 'actor_role' => $role,
                    'target_role' => 'student', 'permission' => 'allowed']);
            }
            MessagePolicy::query()->create(['school_id' => $this->school, 'actor_role' => 'teacher', 'target_role' => 'parent', 'permission' => 'allowed']);
        });
    }

    protected function tearDown(): void
    {
        if ($this->productionBasePath !== null) {
            $this->app->setBasePath($this->productionBasePath);
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        Auth::forgetGuards();
        app(TenantContext::class)->clear();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public static function changes(): array
    {
        return [
            'student moved within school' => ['student', 'transfer'],
            'teacher no longer assigned' => ['teacher', 'remove_teaching'],
            'class no longer active' => ['student', 'close_class'],
            'guardian link removed' => ['parent', 'remove_guardian'],
        ];
    }

    #[DataProvider('changes')]
    public function test_current_owner_authority_is_rechecked_for_retained_class_metadata(string $actor, string $change): void
    {
        $this->actor($actor);
        $host = app(ChatomHostAccess::class);
        $this->scope(fn () => self::assertSame($this->reference, $host->channel(new MessengerChannelRef($this->reference))->chatom_channel_ref));
        $change === 'remove_guardian' ? $this->identity(['action' => $change,
            'parent' => $this->accounts['parent']['id'], 'student' => $this->accounts['student']['id']]) : $this->schoolOwner(['action' => $change]);
        $this->scope(fn () => $this->denies(fn () => $host->channel(new MessengerChannelRef($this->reference))));
        $this->scope(fn () => self::assertSame(1, ChannelMeta::query()->where('school_id', $this->school)->count()));
    }

    public function test_parent_admission_requires_a_child_in_the_target_class_after_transfer(): void
    {
        $this->actor('teacher');
        $host = app(ChatomHostAccess::class);
        $this->scope(fn () => self::assertSame($this->accounts['teacher']['id'],
            $host->create(ChannelKind::ClassChannel, $this->school, [$this->accounts['teacher']['id'], $this->accounts['parent']['id']], $this->classes['class'], null)->id));
        $this->schoolOwner(['action' => 'transfer']);
        $this->scope(fn () => $this->denies(fn () => $host->create(ChannelKind::ClassChannel, $this->school,
            [$this->accounts['teacher']['id'], $this->accounts['parent']['id']], $this->classes['class'], null)));
    }

    public function test_files_viewer_rejects_transferred_student_before_native_channel_access(): void
    {
        $this->actor('student');
        $host = app(ChatomHostAccess::class);
        $this->scope(fn () => self::assertSame($this->reference, $host->channel(new MessengerChannelRef($this->reference))->chatom_channel_ref));
        $this->schoolOwner(['action' => 'transfer']);
        // No native Chatom tables are installed by this host fixture: reaching them would fail this case.
        $this->scope(fn () => $this->denies(fn () => $host->viewer(new MessengerChannelRef($this->reference), $this->accounts['student']['id']), 'MESSENGER_CLASS_AUDIENCE_REQUIRED'));
    }

    public function test_creation_checks_current_school_class_and_target_without_accepting_forged_roles(): void
    {
        $this->actor('teacher');
        $host = app(ChatomHostAccess::class);
        $this->scope(function () use ($host): void {
            $members = [$this->accounts['teacher']['id'], $this->accounts['student']['id']];
            self::assertSame($this->accounts['teacher']['id'], $host->create(ChannelKind::ClassChannel, $this->school, $members, $this->classes['class'], null)->id);
            $this->denies(fn () => $host->create(ChannelKind::ClassChannel, $this->school, $members, $this->classes['other_class'], null));
            $this->denies(fn () => $host->create(ChannelKind::ClassChannel, $this->school,
                [$this->accounts['teacher']['id'], $this->accounts['outsider']['id']], $this->classes['class'], null));
        });
        $this->actor('student');
        $this->scope(fn () => $this->denies(fn () => $host->create(ChannelKind::ClassChannel, $this->school,
            [$this->accounts['student']['id']], $this->classes['class'], null)));
        app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()),
            fn () => $this->denies(fn () => $host->channel(new MessengerChannelRef($this->reference))));
    }

    public static function credentials(): array
    {
        return ['wrong credential' => ['wrong'], 'missing actor grant' => ['ungranted']];
    }

    #[DataProvider('credentials')]
    public function test_school_machine_authority_is_required_for_each_fresh_admission(string $suffix): void
    {
        $this->actor('student');
        $this->scope(fn () => self::assertSame($this->reference, app(ChatomHostAccess::class)->channel(new MessengerChannelRef($this->reference))->chatom_channel_ref));
        putenv('COMMUNITY_SCHOOL_CREDENTIAL='.$this->schoolSecret.$suffix);
        $this->expectException(CapabilityUnavailable::class);
        $this->scope(fn () => app(ChatomHostAccess::class)->channel(new MessengerChannelRef($this->reference)));
    }

    private function actor(string $role): void
    {
        app()->instance('request', Request::create('/__fixture/class-authority', server: [
            'HTTP_X_ACTOR_CREDENTIAL' => $this->accounts[$role]['credential'], 'HTTP_X_ACTOR_ROLE' => 'director',
        ]));
        Auth::forgetGuards();
    }

    private function scope(Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function schoolOwner(array $input): array
    {
        $result = $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/community-authorization.php', $input + [
            'school' => $this->school, 'teacher' => $this->accounts['teacher']['id'], 'student' => $this->accounts['student']['id'],
            'class' => $this->classes['class'] ?? null, 'other_class' => $this->classes['other_class'] ?? null,
        ]);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }

    private function identity(array $input): array
    {
        $result = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-authorization.php', $input);
        self::assertSame('identity_runtime', $result['login']);

        return $result;
    }

    private function denies(Closure $operation, ?string $reason = null): void
    {
        try {
            $operation();
            self::fail('Current class authority was not required.');
        } catch (AuthorizationException $error) {
            self::assertTrue(true);
            if ($reason !== null) {
                self::assertSame($reason, $error->getMessage());
            }
        }
    }
}
