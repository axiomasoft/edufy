<?php

declare(strict_types=1);

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Files\ReviewerPrepareClient;
use Government\Presentation\Internal\ReviewerAdmissionController;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('government');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (($input['action'] ?? null) === 'resubmit') {
    // Explicit legacy staging seam, outside the approval under test; no accepting remote staging claim.
    app()->instance(ReplaceAttachments::class, new class implements ReplaceAttachments
    {
        public function replace(string $attachableType, string $attachableId, array $fileIds): void {}
    });
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): void {
        $process = app(MinistryVettingProcess::class);
        $process->fire('gov_vetting.request_changes', $input['verification'], ['review_notes' => 'concurrent review'], $input['reviewer']);
        $process->fire('gov_vetting.resubmit', $input['verification'], $input['basis'], $input['candidate']);
        // Stored completed prescreen fixture through named FSM edges, never a current Moderation producer claim.
        app(VettingOwnerReads::class)->run(function (): void {
            app(VettingOwnerReads::class)->administratorIds(fn () => app(PlatformAdministratorDirectory::class)->administratorIds());
        }, function () use ($input): void {
            $request = CallContext::uuid();
            $fsm = app(StateMachinePort::class);
            $fsm->fire('gov_vetting.start_prescreen', 'gov_vetting', $input['verification'], payload: ['request_id' => $request]);
            $fsm->fire('gov_vetting.prescreen_allow', 'gov_vetting', $input['verification'], payload: [
                'verdict' => 'allow', '_expected_request_id' => $request, '_expected_basis_revision' => 1]);
        });
    });
    echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login,
        'subject' => MinistryStaffVerification::query()->findOrFail($input['verification'])->attributesToArray()], JSON_THROW_ON_ERROR);

    return;
}
$stack = HandlerStack::create();
$stack->push(static fn ($next) => static function ($request, $options) use ($next) {
    return $next($request, $options)->then(static function ($response) use ($request) {
        if (str_ends_with($request->getUri()->getPath(), '/attachments/prepare') && $response->getStatusCode() === 200) {
            // The actual Files transaction has committed; Government has not received/checkpointed the reply.
            posix_kill(getmypid(), SIGKILL);
            throw new RuntimeException('Named crash injection failed.');
        }

        return $response;
    });
});
app()->instance(ReviewerPrepareClient::class, new ReviewerPrepareClient(new WireClient(
    new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
    new OwnerEndpoint('government', 'files', getenv('GOVERNMENT_FILES_URL'), getenv('GOVERNMENT_FILES_CREDENTIAL'), true),
    http: new Client(['handler' => $stack]))));
$request = Request::create('/internal/v1/vetting/approve', 'POST', server: ['CONTENT_TYPE' => 'application/json'],
    content: json_encode($input['envelope'], JSON_THROW_ON_ERROR));
$request->headers->set('Authorization', 'Bearer '.$input['bearer']);
$request->headers->set('X-Edufy-Files-Actor-Credential', $input['f']);
$response = app(ReviewerAdmissionController::class)($request);
echo json_encode(['status' => $response->getStatusCode()], JSON_THROW_ON_ERROR);
