<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Infrastructure\ControLLM\Ed25519SnapshotSigner;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('ai');

$arguments = $argv ?? [];
$worker = PHP_SAPI === 'cli' && ($arguments[1] ?? null) === 'execute';
if (PHP_SAPI !== 'cli-server' && ! $worker) {
    require dirname(__DIR__).'/Support/AiPolicy.php';
    $input = json_decode($arguments[1] ?? throw new InvalidArgumentException('Missing fixture input.'), true, flags: JSON_THROW_ON_ERROR);
    AiPolicy::forPlatform();
    app()->call([new AiAgentsSeeder, 'run']);
    $card = $input['card'];
    $signed = app(Ed25519SnapshotSigner::class)->sign($card, 'edufy-ai-core', $card['issuer_key_id'], new DateTimeImmutable);
    app(RateCardAdminService::class)->upsert($signed, $input['actor']);
    foreach ($input['schools'] as $school) {
        AiPolicy::forSchool($school);
        DB::table('cllm_policy_accounts')->insert(['account_key' => 'tenant:'.$school.':scale:4',
            'scope_kind' => 'tenant', 'dimension_key' => 'scale:4', 'unit_kind' => 'credit_minor']);
    }
    // Files consumes the signed package snapshot. Commerce keeps the signed Wire envelope.
    $native = app(RateCardAdminService::class)->nativeSignature(RateCardAdminService::snapshot($signed), $signed['issued_at']);
    echo json_encode($native->toArray(), JSON_THROW_ON_ERROR);

    return;
}

$actor = (string) getenv('P93_ACTOR');
$schools = array_values(json_decode((string) getenv('P93_SCHOOLS'), true, flags: JSON_THROW_ON_ERROR));
app()->instance(ActorPrincipal::class, new readonly class($actor, $schools, (string) getenv('P93_DELEGATION_KEY')) implements ActorPrincipal
{
    public function __construct(private string $actor, private array $schools, private string $key) {}

    public function accountId(?string $credential, ?string $schoolId, string $operation): string
    {
        throw new WireException(ErrorCode::Forbidden);
    }

    public function accountIdForRun(?string $credential, ?string $schoolId, string $runId, string $operation): string
    {
        if (! in_array($schoolId, $this->schools, true) || ! in_array($operation, ['ai.runs.request', 'ai.runs.events.read'], true)
            || ! hash_equals(hash_hmac('sha256', $schoolId.':'.$runId, $this->key), $credential ?? '')) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->actor;
    }
});
app()->instance(SchoolMembershipReader::class, new readonly class($actor, $schools) implements SchoolMembershipReader
{
    public function __construct(private string $actor, private array $schools) {}

    public function schoolIds(string $userId): array
    {
        return $userId === $this->actor ? $this->schools : [];
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $allowed = in_array($schoolId, $this->schoolIds($userId), true);

        return new SchoolMembershipData(false, false, $allowed ? ['teacher'] : [], [], $allowed);
    }
});
$trace = static function (array $entry): void {
    file_put_contents((string) getenv('P93_AI_TRACE'), json_encode($entry, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
};
Http::preventStrayRequests();
Http::fake(['https://provider.test/v1/chat/completions' => static function (ProviderRequest $request) use ($trace) {
    if (DB::transactionLevel() !== 0 || ($request['max_completion_tokens'] ?? 0) < 1) {
        throw new LogicException('Provider call bypassed the paid dispatch bounds.');
    }
    $trace(['operation' => 'model.generate']);

    return Http::response([
        'id' => 'chatcmpl-p93-test', 'object' => 'chat.completion', 'created' => time(), 'model' => config('aicore.providers.openai.model'),
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => '{"text":"Reviewed agreement."}'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15,
            'prompt_tokens_details' => ['cached_tokens' => 0], 'completion_tokens_details' => ['reasoning_tokens' => 0]],
    ]);
}]);

if ($worker) {
    [, , $school, $task] = $arguments;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), static function () use ($school, $task): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school)->where('task_id', $task)->sole();
        if ($execution->state === AiRunExecution::QUEUED) {
            app(ExecuteRunExecution::class)->execute($school, $execution->id);
        }
    });

    return;
}

$kernel = app(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$path = $request->getPathInfo();
$body = $request->json()->all();
$school = $body['scope']['id'] ?? null;
$trace(['operation' => app(ContractCatalog::class)->byPath('ai', $path)?->id,
    'school_id' => $school, 'status' => $response->getStatusCode()]);
if ($path === '/internal/v1/runs/request' && $response->getStatusCode() === 202) {
    $result = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
    (new Process([PHP_BINARY, __FILE__, 'execute', $school, $result['task_id']], env: getenv()))->mustRun();
}
$response->send();
$kernel->terminate($request, $response);
