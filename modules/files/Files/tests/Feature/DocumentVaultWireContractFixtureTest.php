<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Files\Tests\Support\FixedActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Vaulter\Drive\Actions\Drives\DeleteDriveAction;
use Vaulter\Drive\Actions\Drives\PurgeDriveStepAction;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Actions\Trash\TrashNodeAction;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Data\Trash\TrashNodeInput;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;

require_once __DIR__.'/DocumentVaultWireTest.php';

final class DocumentVaultWireContractFixtureTest extends DocumentVaultWireCase
{
    public function test_document_and_commerce_wire_contracts_under_the_files_runtime_login(): void
    {
        $store = 'files.documents.store_immutable';
        $document = $this->success($this->wire($store, $this->payload()));
        $staged = $this->stage(self::PDF.str_repeat('x', 15_728_641));
        $context = $this->context($store);
        $client = $this->client('commerce');
        $first = $client->call(operationId: $store, payload: $staged, context: $context);
        $firstData = $this->success($first);
        self::assertFalse($first->replayed);
        $this->expire($staged['staged_upload_id']);
        $repeat = $client->call(operationId: $store, payload: $staged, context: $context);
        self::assertTrue($repeat->replayed);
        self::assertEquals($firstData, $this->success($repeat));

        $grantOperation = 'files.documents.issue_read_grant';
        $grantPayload = $this->tuple($document);
        $grantContext = $this->context($grantOperation);
        $grant = $this->success($client->call($grantOperation, $grantPayload, $grantContext));
        $grantReplay = $client->call($grantOperation, $grantPayload, $grantContext);
        self::assertTrue($grantReplay->replayed);
        self::assertEquals($grant, $this->success($grantReplay));
        self::assertSame($document['blob_ref'], $grant['blob_ref']);
        $this->requestUrl('GET', $grant['stream_url'])->assertOk();
        self::assertSame(self::PDF, $this->requestUrl('GET', $grant['stream_url'])->streamedContent());
        self::assertSame(ErrorCode::Forbidden, $this->wire($grantOperation, $grantPayload, tenant: '01920000-0000-7000-8000-0000000000b2')->error);
        foreach ([1, 300] as $ttl) {
            $this->success($this->wire($grantOperation, array_replace($grantPayload, ['ttl_seconds' => $ttl])));
        }
        self::assertSame(ErrorCode::Invalid, $this->wire($grantOperation, array_replace($grantPayload, ['ttl_seconds' => 301]))->error);

        $this->within(function () use ($document): void {
            // A new head must not change the bytes selected by the existing grant.
            $drive = app(Vaulter::class)->drive(Drive::findOrFail($document['drive_id']))->asSystem('P3.4 revision fixture');
            config(['queue.default' => 'database']);
            $drive->files()->addRevision($document['node_id'], UploadSource::fromString(self::PDF."% new revision\n", 'invoice.pdf'));
        });
        self::assertSame(self::PDF, $this->requestUrl('GET', $grant['stream_url'])->streamedContent());

        $verify = 'files.documents.verify_integrity';
        $verifyPayload = ['node_id' => $document['node_id'], 'revision_id' => $document['revision_id'], 'expected_sha256' => $document['sha256']];
        $integrity = $this->success($this->wire($verify, $verifyPayload));
        self::assertTrue($integrity['verified']);
        self::assertTrue($integrity['has_active_legal_hold']);
        self::assertSame('2032-01-01T00:00:00Z', $integrity['effective_hold_until']);

        $test = $this->success($this->wire($store, $this->payload(env: 'test'), environment: 'test'));
        self::assertNotSame($document['drive_id'], $test['drive_id']);
        self::assertSame(ErrorCode::Forbidden, $this->wire($grantOperation, $this->tuple($test))->error);
        $this->success($this->wire($grantOperation, $this->tuple($test), environment: 'test'));

        $hold = 'files.documents.apply_legal_hold';
        $holdPayload = ['drive_id' => $document['drive_id'], 'target_kind' => 'revision', 'target_id' => $document['revision_id'],
            'reason' => 'statutory_accounting_402fz', 'document_category' => 'invoice', 'reporting_year' => 2026];
        $missingYear = $this->wire($hold, array_diff_key($holdPayload, ['reporting_year' => true]));
        self::assertSame(ErrorCode::Invalid, $missingYear->error);
        self::assertContains(['pointer' => '/payload', 'reason' => 'schema.required'], $missingYear->details);
        $nullYear = $this->wire($hold, array_replace($holdPayload, ['reporting_year' => null]));
        self::assertSame(ErrorCode::Invalid, $nullYear->error);
        self::assertContains(['pointer' => '/payload/reporting_year', 'reason' => 'schema.type'], $nullYear->details);
        $extended = $this->success($this->wire($hold, $holdPayload + ['requested_until' => '2033-01-01T00:00:00Z']));
        self::assertSame('2033-01-01T00:00:00Z', $extended['effective_hold_until']);
        $belowFloor = $this->wire($hold, $holdPayload + ['requested_until' => '2031-01-01T00:00:00Z'], caller: 'admin');
        self::assertSame(422, $belowFloor->httpStatus);
        self::assertSame('statutory_minimum_cannot_be_reduced', $belowFloor->details[0]['reason']);
        self::assertSame(422, $this->wire($hold, $holdPayload + ['requested_until' => '2021-01-01T00:00:00Z'])->httpStatus);

        $folder = 'files.crm_vault.ensure_folder';
        $crm = ['drive_profile' => 'crm-school-vault', 'owner_ref' => 'school_crm:'.$this->school, 'properties' => (object) ['kind' => 'lead']];
        $alpha = $this->success($this->wire($folder, $crm + ['folder_path' => '/alpha'], caller: 'school'));
        $this->success($this->wire($folder, $crm + ['folder_path' => '/beta'], caller: 'school'));
        $existing = $this->success($this->wire($folder, $crm + ['folder_path' => '/alpha'], caller: 'school'));
        self::assertTrue($alpha['created']);
        self::assertFalse($existing['created']);
        self::assertSame($alpha['node_id'], $existing['node_id']);
        $listing = 'files.drive.nodes.list';
        $listPayload = ['drive_profile' => $crm['drive_profile'], 'owner_ref' => $crm['owner_ref'], 'limit' => 1];
        $page = $this->success($this->wire($listing, $listPayload, caller: 'admin'));
        $next = $this->success($this->wire($listing, $listPayload + ['cursor' => $page['next_cursor']], caller: 'admin'));
        self::assertCount(1, $page['items']);
        self::assertCount(1, $next['items']);
        self::assertNotSame($page['items'][0]['node_id'], $next['items'][0]['node_id']);
        self::assertNull($next['next_cursor']);
        self::assertSame(ErrorCode::Forbidden, $this->wire($listing, $listPayload, caller: 'admin', tenant: '01920000-0000-7000-8000-0000000000b2')->error);

        $asset = $this->success($this->wire($store, $this->payload(filename: 'asset.pdf', profile: 'school-materials')));
        $assetOperation = 'files.commerce_assets.issue_read_grant';
        $assetPayload = $this->tuple($asset) + ['order_id' => '01920000-0000-7000-8000-00000000ce01'];
        $assetContext = $this->context($assetOperation);
        $assetGrant = $this->success($client->call($assetOperation, $assetPayload, $assetContext));
        $assetReplay = $client->call($assetOperation, $assetPayload, $assetContext);
        self::assertTrue($assetReplay->replayed);
        self::assertEquals($assetGrant, $this->success($assetReplay));
        self::assertSame(self::PDF, $this->requestUrl('GET', $assetGrant['stream_url'])->streamedContent());
        self::assertSame(ErrorCode::Forbidden, $this->wire($assetOperation, $assetPayload, caller: 'school')->error);
        self::assertSame(ErrorCode::Forbidden, $this->wire($assetOperation, $this->tuple($document) + ['order_id' => $assetPayload['order_id']])->error);

        $key = $this->within(fn () => DB::table('v_blobs')->where('id', substr($document['blob_ref'], 8))->value('storage_key'));
        Storage::disk('files')->put($key, 'damaged ciphertext');
        self::assertFalse($this->success($this->wire($verify, $verifyPayload))['verified']);
        $this->assertDeletionIsBlocked($document);

        $before = $this->requests;
        $refusal = DB::transaction(fn () => $this->wire($verify, $verifyPayload));
        self::assertSame($before, $this->requests);
        self::assertSame(ErrorCode::Unavailable, $refusal->error);
        self::assertSame(Outcome::NotApplied, $refusal->outcome);
        self::assertSame([['reason' => 'wire.in_transaction']], $refusal->details);
    }

    private function tuple(array $document): array
    {
        return array_intersect_key($document, array_flip(['node_id', 'revision_id', 'blob_ref'])) + [
            'actor_id' => FixedActor::ACCOUNT, 'ttl_seconds' => 120, 'purpose' => 'document_download',
        ];
    }

    private function assertDeletionIsBlocked(array $document): void
    {
        foreach (['trash', 'purge', 'delete', 'finish'] as $action) {
            $this->assertThrows(fn () => $this->within(function () use ($action, $document): void {
                $drive = Drive::findOrFail($document['drive_id']);
                $node = Node::findOrFail($document['node_id']);
                $context = DriveContext::system($drive, OperationGuard::PURGE_REASON);
                if ($action === 'finish') {
                    DB::table('v_drives')->where('id', $drive->id)->update(['status' => 'deleting']);
                }
                match ($action) {
                    'trash' => app(TrashNodeAction::class)->execute($context, new TrashNodeInput($node)),
                    'purge' => app(PurgeNodeAction::class)->execute($context, new PurgeNodeInput($node, bypassTrashRequirement: true)),
                    'delete' => app(DeleteDriveAction::class)->execute($context),
                    'finish' => (new \ReflectionMethod(PurgeDriveStepAction::class, 'finish'))->invoke(
                        app(PurgeDriveStepAction::class), $context, $drive->rootNode()->first(), $this->school),
                };
            }), static function (\Throwable $error): bool {
                return $error instanceof NodeDeletionBlockedException && $error->httpStatus() === 423;
            });
        }
    }

}
