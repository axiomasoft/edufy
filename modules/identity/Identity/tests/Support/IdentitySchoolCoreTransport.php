<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Identity\Infrastructure\Clients\School\HttpSchoolMembershipReader;

const IDENTITY_CORE_ACTOR = '01920000-0000-7000-8000-0000000008a1';
const IDENTITY_CORE_SCHOOL = '01920000-0000-7000-8000-0000000008b1';
const IDENTITY_CORE_OTHER = '01920000-0000-7000-8000-0000000008c1';

/** Contract-double component evidence; the School owner is tested separately. */
function identityCoreFacts(): array
{
    return [
        'actor_id' => IDENTITY_CORE_ACTOR,
        'memberships' => [[
            'school_id' => IDENTITY_CORE_SCHOOL, 'student' => true, 'parent' => false,
            'staff' => false, 'staff_verified' => false, 'positions' => [],
            'homeroom_class_ids' => [], 'teaching_class_ids' => [],
        ]],
        'roles' => [], 'decision_version' => 'v1:first',
    ];
}

trait IdentitySchoolCoreTransport
{
    protected ?DoubleServer $double = null;

    protected array $history = [];

    protected HttpSchoolMembershipReader $reader;

    protected function startSchoolCoreTransport(): void
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'identity',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/identity-core-'.bin2hex(random_bytes(4)), $autoload))->start();
        $this->history = [];
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->history));
        $client = new WireClient($catalog, $this->double->endpoint(), ['connect' => 0.1, 'default' => 0.3], new Client(['handler' => $stack]));
        $this->reader = new HttpSchoolMembershipReader($client);
        $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => identityCoreFacts()]]]);
    }
}
