<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Prepare\PrepareAttachments;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Infrastructure\Vaulter\Ai;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\Gating\RequireTenantVaulterFeatureMiddleware;
use Files\Infrastructure\Vaulter\Gating\TenantFeatureEntitlementPort;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext as OfficeContext;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Access\CollaborationAccessPolicy;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Enums\Documents\DocumentWriteMode;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\Repositories\RevisionPinRepository;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Exchange\ExchangeWire;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;
use Vaulter\Sheets\Runtime\CanonicalJson;
use Vaulter\ValueObjects\Access\Actor;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');

if (PHP_SAPI === 'cli-server') {
    $fixture = json_decode((string) getenv('P93_FILES_ACTORS'), true, flags: JSON_THROW_ON_ERROR);
    app()->instance(CanonicalActor::class, new readonly class($fixture['credentials']) implements CanonicalActor
    {
        public function __construct(private array $accounts) {}

        public function accountId(?string $credential): ?string
        {
            return $this->accounts[$credential ?? ''] ?? null;
        }
    });
    app()->instance(ObjectPermission::class, new readonly class($fixture['acl'] ?? []) implements ObjectPermission
    {
        public function __construct(private array $acl) {}

        public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool
        {
            return $ownerService === 'school' && $objectType === 'document' && $purpose === 'downloads.authorize'
                && ($this->acl[$scopeId][$objectId] ?? null) === [$accountId, $expectedRevision];
        }
    });
    $kernel = app(Kernel::class);
    $request = Request::capture();
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);

    return;
}

$input = json_decode($argv[1] ?? throw new InvalidArgumentException('Missing fixture input.'), true, flags: JSON_THROW_ON_ERROR);
$school = $input['school'];
$vaulterTx = static fn (Closure $work) => app(VaulterDatabase::class)->transaction($work);
$subject = static fn (string $id): Actor => Actor::user((new User)->setKeyType('string')->setIncrementing(false)->forceFill(['id' => $id]));
$exchange = static fn (string $operation, string $bytes): string => ExchangeWire::decodeOutput(
    app(WorkbookExchangeRuntime::class)->exchange((object) [
        'version' => 1, 'request_id' => CallContext::uuid(), 'operation' => $operation, 'format' => 'csv',
        'profile_id' => WorkbookCodec::PROFILE, 'input_sha256' => hash('sha256', $bytes),
        'input_b64' => base64_encode($bytes), 'options' => new stdClass,
    ]),
);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $school), static function () use ($input, $school, $vaulterTx, $subject, $exchange): array {
    if ($input['action'] === 'office_ai') {
        return runOfficeAiFixture($input, $school);
    }
    if ($input['action'] === 'grant_office_owner') {
        return $vaulterTx(static function () use ($school, $input): array {
            $drive = Drive::query()->where('tenant_id', $school)->findOrFail($input['drive']);
            app(Vaulter::class)->drive($drive)->asSystem('CRM office fixture')->access()
                ->grant($drive->root_node_id, new GrantInput(Subject::make('user', $input['actor']), RoleRegistry::OWNER));

            return [];
        });
    }
    if ($input['action'] === 'prepare_attachment') {
        $upload = app(CreateUpload::class)->execute('school', 'document', 'text/plain', strlen($input['bytes']),
            hash('sha256', $input['bytes']), 'school', $school);
        $file = app(AcceptBytes::class)->execute($upload->id, $input['bytes'], 'school');
        $file->forceFill(['uploaded_by' => $input['actor']])->save();
        app(PrepareAttachments::class)->store($input['operation'], 'school', 'document', $input['object'], $input['actor'],
            [$file->id], 1, 'attachments.prepare', 'school', $school);

        return ['file' => $file->id];
    }
    if ($input['action'] === 'bindings') {
        return DB::table('att_bindings')->where('scope_id', $school)->where('file_version_id', $input['file'])
            ->whereNull('revoked_at')->get(['object_id', 'object_revision', 'file_version_id'])->toArray();
    }
    if ($input['action'] === 'billing_pdfs') {
        return app(VaulterDatabase::class)->transaction(static function () use ($school): array {
            $drive = Drive::query()->where('tenant_id', $school)->where('profile', 'billing-legal-docs')->sole();
            $holds = DB::table('att_legal_holds')->where(['tenant_id' => $school, 'drive_id' => $drive->id,
                'target_kind' => 'revision', 'status' => 'active'])->orderBy('target_id')->get();
            $pdfs = [];
            foreach ($holds as $hold) {
                $revision = FileRevision::query()->where('tenant_id', $school)->findOrFail($hold->target_id);
                $blob = $revision->blob()->where('tenant_id', $school)->sole();
                $pdfs[] = ['revision_id' => $revision->id, 'mime' => $revision->mime_type,
                    'sha256' => $revision->sha256, 'hold_until' => $hold->hold_until,
                    'bytes_present' => app(ContentStore::class)->exists($blob->storage_key, $blob->disk)];
            }

            return $pdfs;
        });
    }
    if ($input['action'] === 'inspect_docx_hold') {
        return $vaulterTx(static function () use ($school, $input): array {
            $hold = (array) DB::table('att_legal_holds')->where(['tenant_id' => $school, 'drive_id' => $input['drive'],
                'target_kind' => 'revision', 'target_id' => $input['revision']])->sole(['id', 'status', 'hold_until']);
            $drive = Drive::query()->where('tenant_id', $school)->findOrFail($input['drive']);
            $nodes = app(Vaulter::class)->drive($drive)->asSystem('CRM legal-hold probe')->nodes();
            $blocked = [];
            foreach (['file' => $input['node'], 'folder' => $input['folder']] as $target => $node) {
                try {
                    $nodes->trash($node);
                } catch (NodeDeletionBlockedException $failure) {
                    if (! preg_match('/ Reason: ([a-z0-9_]+)\.$/', $failure->getMessage(), $matches)) {
                        throw $failure;
                    }
                    $blocked[$target] = $matches[1];
                }
            }

            return $hold + ['blocked' => $blocked];
        });
    }
    if ($input['action'] === 'node_exists') {
        return $vaulterTx(fn () => ['exists' => DB::table('v_nodes')->where('tenant_id', $school)
            ->where('parent_id', $input['folder'])->where('name', $input['name'])->exists()]);
    }
    if ($input['action'] === 'editor') {
        $runtime = app(DocxExchangeRuntime::class);
        $fixture = dirname(__DIR__, 5).'/.private/vaulter-editor-pro/tests/corpus/docx/d4-revisions.docx';
        $import = $runtime->importDocx(file_get_contents($fixture), 'revisions', options: ['stripSectionAndReviewMetadata' => false]);
        if ($import->blocked || $import->revisions === []) {
            throw new LogicException('The contract redline fixture did not import its tracked changes.');
        }
        $export = $runtime->exportDocx($import->document, 'revisions', options: ['projection' => 'review'], revisions: $import->revisions);
        if ($export->blocked || $export->docxBytes === null) {
            throw new LogicException('The tracked contract did not export to DOCX.');
        }
        $again = $runtime->importDocx($export->docxBytes, 'revisions');

        return $vaulterTx(static function () use ($school, $input, $subject, $import, $export, $again): array {
            $drive = Drive::query()->where('tenant_id', $school)->findOrFail($input['drive']);
            $context = DriveContext::for($drive, $subject($input['actor']), CallContext::uuid());
            $docs = app(DocumentsManager::class)->forContext($context);
            $doc = $docs->create('Redlined enrollment agreement', 'vaulter/rich-text', $again->document, parent: $input['folder']);
            $revision = $docs->snapshot($doc);
            $pins = app(RevisionPinRepository::class);
            $pins->upsert($revision->id, $revision->documentId, $school, PinReason::ReviewBase, 1, 1, 'user:'.$input['actor']);

            return ['redlines' => count($import->revisions), 'exported_redlines' => count($again->revisions),
                'docx' => base64_encode($export->docxBytes), 'revision' => $revision->id,
                'protected' => $pins->protectedRevisionIds($revision->documentId)];
        });
    }
    if ($input['action'] === 'sheets') {
        $workbook = $exchange('import', $input['csv']);
        $data = json_decode($workbook, flags: JSON_THROW_ON_ERROR);
        $row = $data->native->sheets->sheet_1->cellData->{'0'};
        $imported = array_values(array_map(static fn ($cell) => $cell->v, (array) $row));
        foreach (str_getcsv(trim($input['csv']), escape: '') as $column => $formulaLikeText) {
            // Text typed into a workbook does not go through the CSV import sanitizer.
            $row->{(string) $column}->v = $formulaLikeText;
        }
        $export = $exchange('export', CanonicalJson::encode($data));

        return app(EdufyVaulterTenantResolver::class)->withinSchoolSession(static function () use ($input, $school, $subject, $imported, $export): array {
            $drive = Drive::query()->where('tenant_id', $school)->findOrFail($input['drive']);
            $context = DriveContext::for($drive, $subject($input['actor']), CallContext::uuid());
            $docs = app(DocumentsManager::class)->forContext($context);
            $sheet = $docs->create('Tuition budget and grade sheet', 'vaulter/spreadsheet', parent: $input['folder']);
            $ops = app(WorkbookOperations::class);
            $before = $ops->catalog($context, $sheet->id);
            $command = new WorkbookCommand(CallContext::uuid(), 'exact_base', $before['marker']->generation, $before['etag'], [
                (object) ['kind' => 'set_number', 'sheet_id' => $before['workbook']->native->sheetOrder[0],
                    'row' => 1, 'column' => 1, 'expected' => null, 'value' => 42],
            ]);
            $state = $ops->commit($context, $sheet->id, $command)['state'];
            $custody = DB::table('v_sheets_commands')->where('tenant_id', $school)
                ->where('command_id', $command->id)->sole(['tenant_id', 'subject_id']);

            return ['imported' => $imported,
                'exported' => str_getcsv(trim($export), escape: ''), 'state' => $state,
                'workbook' => $sheet->id, 'command' => $command->id, 'custody' => $custody];
        });
    }
    if ($input['action'] === 'sheets_other_school') {
        return $vaulterTx(fn () => [
            'drive_visible' => app(Vaulter::class)->findDriveById($input['drive']) !== null,
            'workbook_visible' => DB::table('v_nodes')->where('tenant_id', $school)->where('id', $input['workbook'])->exists(),
            'command_visible' => DB::table('v_sheets_commands')->where('tenant_id', $school)->where('command_id', $input['command'])->exists(),
        ]);
    }
    if ($input['action'] === 'collaboration') {
        require __DIR__.'/room-redis.php';
        $request = Request::create('/crm/rooms');
        $request->attributes->set('edufy_actor_ref', $input['guest']);
        app()->instance('request', $request);
        $gate = app(RequireTenantVaulterFeatureMiddleware::class);
        $response = $gate->handle($request, static function () use ($input, $school, $subject, $vaulterTx) {
            $drive = $vaulterTx(fn () => Drive::query()->where('tenant_id', $school)->findOrFail($input['drive']));
            $owner = DriveContext::for($drive, $subject($input['actor']), CallContext::uuid());
            $guest = DriveContext::for($drive, $subject($input['guest']), CallContext::uuid());
            $documents = app(DocumentsManager::class);
            $docs = $documents->forContext($owner);
            $nodes = [
                'yjs' => $docs->create('Agreement room', 'vaulter/rich-text', parent: $input['folder']),
                'univer-sheets' => $docs->create('Budget room', 'vaulter/spreadsheet', parent: $input['folder']),
            ];
            $sheets = app(WorkbookRoomSession::class);
            $sheet = $nodes['univer-sheets'];
            $catalog = app(WorkbookOperations::class)->catalog($owner, $sheet->id);
            $sheets->switchProfile($owner, $sheet->id, DocumentWriteMode::Journal, $catalog['etag']);
            $access = app(Vaulter::class)->drive($drive)->asSystem('CRM test ACL administration')->access();
            $tokens = app(RoomTokens::class);
            $policy = app(CollaborationAccessPolicy::class);
            $result = [];
            foreach ($nodes as $protocol => $node) {
                $grant = $access->grant($node->id, new GrantInput(Subject::make('user', $input['guest']), RoleRegistry::WRITER));
                $session = $protocol === 'yjs'
                    ? $documents->forContext($guest)->collaborationSession($node, clientBuild: 'edufy-p93')
                    : $sheets->issue($guest, $node->id);
                $call = $tokens->verify($session->token, $session->version);
                if ($call === null) {
                    throw new LogicException('The issued room token failed owner verification.');
                }
                $strict = $protocol === 'yjs'
                    ? ($session->options['writer_binding'] ?? false) && Str::isUuid($call->sessionId ?? '') && $call->clientBuild === 'edufy-p93'
                    : $call->profile === 'strict';
                $before = $vaulterTx(fn () => $tokens->isCurrent($call));
                $access->revoke($node->id, $grant);
                $after = $vaulterTx(fn () => [
                    'current' => $tokens->isCurrent($call),
                    'authorized' => $policy->evaluateAuthenticationReference(
                        $guest->actor, $drive->id, $node->id, $school, CallContext::uuid(),
                    ) !== null,
                ]);
                $result[$protocol] = ['protocol' => $session->protocol, 'strict' => $strict,
                    'tenant_id' => $call->tenant, 'subject_id' => $call->principal->id, 'writable' => $call->mayStore(),
                    'current_before_revoke' => $before, 'current_after_revoke' => $after['current'],
                    'authorized_after_revoke' => $after['authorized']];
            }

            return response()->json($result);
        }, 'vaulter.collab.realtime', 'vaulter.sheets.realtime');
        if (! $response->isSuccessful()) {
            throw new LogicException('The CRM guest could not enter the collaboration route: '.$response->getStatusCode());
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    throw new LogicException('Unknown Files CRM fixture action.');
});
echo json_encode($result, JSON_THROW_ON_ERROR);

function runOfficeAiFixture(array $input, string $school): array
{
    $catalog = app(ContractCatalog::class);
    $transport = new Client(['handler' => static function (RequestInterface $request) use ($catalog, $input) {
        $operation = $catalog->byPath('identity', $request->getUri()->getPath());
        $call = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $reply = json_decode(json_encode($operation->examples['response'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $reply['operation_id'] = $call['operation_id'];
        $body = &$reply['data']['result'];
        $body['run_id'] = $call['payload']['run_id'];
        if ($operation->id === 'identity.principals.delegate_async_run') {
            $body['school_id'] = $call['scope']['id'];
            $body['account_id'] = $input['actor'];
            $body['delegation_id'] = CallContext::uuid();
            $body['actor_credential'] = hash_hmac('sha256', $body['school_id'].':'.$body['run_id'], (string) getenv('P93_DELEGATION_KEY'));
            $body['expires_at'] = now()->addMinutes(10)->toIso8601ZuluString();
        } elseif ($operation->id === 'identity.principals.revoke_delegation') {
            $body['delegation_id'] = $call['payload']['delegation_id'];
            $body['revoked_at'] = now()->toIso8601ZuluString();
        } else {
            throw new LogicException('Unexpected Identity delegation operation.');
        }

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode($reply, JSON_THROW_ON_ERROR)));
    }]);
    $identity = new WireClient($catalog, new OwnerEndpoint('files', 'identity', 'https://identity.test', str_repeat('i', 32)), http: $transport);
    app()->instance(Ai\FilesRunDelegationCredentialProvider::class,
        new Ai\FilesRunDelegationCredentialProvider(app(Ai\RunDelegationStore::class), $identity));
    app()->instance(HostPolicy::class, new Ai\TarifflerVaulterAiHostPolicy(
        app(TenantFeatureEntitlementPort::class), app(Ai\SignedRateCardPricingReader::class), 'openai/'.$input['model'],
    ));
    Queue::fake([ResumeOfficeRun::class]);
    $executor = app(Ai\EdufyResumableOfficeExecutor::class);
    $context = new OfficeContext($school, 'school:'.$school, 'user:'.$input['actor'], $input['profile'],
        attributes: ['actor_credential' => 'test-interactive-school-source']);
    try {
        $run = $executor->dispatchHttp($context, ['source_event_id' => CallContext::uuid(), 'prompt' => 'Review the enrollment agreement.']);
    } catch (OfficeException $failure) {
        return ['dispatch' => $failure->errorCode->value];
    }
    Queue::assertPushed(ResumeOfficeRun::class, static fn ($job) => $job->tenantId === $school && $job->runId === $run->runId);
    $result = $executor->executeRun($context, $run->runId);
    $steps = app(Runs::class)->listSteps($context, $run->runId);

    return ['dispatch' => 'queued', 'state' => $result->state, 'executor' => $executor->key(),
        'verified_tokens' => array_sum(array_map(static fn ($step) => (int) $step->inputTokens + (int) $step->outputTokens, $steps))];
}
