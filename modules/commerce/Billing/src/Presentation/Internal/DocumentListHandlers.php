<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustDocumentListQuery;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billium\Core\Database\RlsSessionContext;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DocumentListHandlers
{
    public function __construct(private EdufyAuthorityVerifier $authority) {}

    public function handle(OperationRequest $request): HandlerResult
    {
        $this->authority->authorizeManagement($request, null, read: true);
        $payload = $request->payload;
        $from = new DateTimeImmutable($payload['period_from'].'T00:00:00Z');
        $until = (new DateTimeImmutable($payload['period_to'].'T00:00:00Z'))->modify('+1 day');
        $cursor = $payload['cursor'];
        if ($from >= $until || ($cursor !== null && ! preg_match('/\A[1-9][0-9]{0,18}\z/', $cursor))) {
            throw new WireException(ErrorCode::Invalid);
        }

        $rust = config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST;
        $db = $rust ? DB::connection() : DB::connection(config('billium.connection'));

        return $db->transaction(function () use ($db, $request, $payload, $from, $until, $cursor, $rust): HandlerResult {
            [$seller, $environment, $installation, $profile] = self::account($db, $request, $payload['billing_account_ref']);
            if ($rust) {
                $rows = app(RustDocumentListQuery::class)->rows($db, $seller, $profile->billium_account_ref,
                    $environment, $payload, $from, $until);
            } else {
                RlsSessionContext::applyForValues($db, $installation, $seller, $environment);
                $base = static fn () => $db->table('commerce.billium_document_legal as d')
                    ->where(['d.seller_ref' => $seller, 'd.environment' => $environment])
                    ->whereIn('d.document_type', $payload['document_types'])
                    ->where('d.issued_at', '>=', $from)->where('d.issued_at', '<', $until)
                    ->when($cursor !== null, static fn ($query) => $query->where('d.id', '<', $cursor))
                    ->orderByDesc('d.id')->limit($payload['limit'] + 1);
                $direct = $base()->where('d.terms_snapshot->billingAccountRef', $profile->billium_account_ref)->get();
                $directSnake = $base()->where('d.terms_snapshot->billing_account_ref', $profile->billium_account_ref)->get();
                $boundRefs = $db->table('commerce.bil_document_render_bindings')
                    ->where(['seller_ref' => $seller, 'environment' => $environment, 'billing_account_ref' => $profile->billium_account_ref])
                    ->pluck('legal_document_ref')->all();
                $bound = $boundRefs === [] ? collect() : $base()->whereIn('d.legal_document_ref', $boundRefs)->get();
                $rows = $direct->concat($directSnake)->concat($bound)->unique('id')->sortByDesc('id')->take($payload['limit'] + 1)->values();
            }
            $page = $rows->take($payload['limit']);
            $refs = $page->pluck('legal_document_ref');
            $bindings = $db->table('commerce.bil_document_render_bindings')
                ->where(['seller_ref' => $seller, 'environment' => $environment, 'billing_account_ref' => $profile->billium_account_ref])
                ->whereNotNull('blob_ref')->whereIn('legal_document_ref', $refs)->orderBy('upload_key')->pluck('blob_ref', 'legal_document_ref');

            return new HandlerResult(['result' => [
                'items' => $page->map(static function (object $row) use ($bindings): array {
                    $blob = $bindings[$row->legal_document_ref] ?? $row->vaulter_file_ref ?? null;
                    [$scheme, $node, $revision] = array_pad(explode(':', $blob ?? '', 4), 3, null);
                    $hasArtifact = $scheme === 'vaulter' && is_string($node) && Str::isUuid($node)
                        && is_string($revision) && Str::isUuid($revision);

                    return [
                        'legal_document_ref' => $row->legal_document_ref, 'legal_number' => $row->legal_number,
                        'document_type' => $row->document_type, 'status' => $row->status, 'currency' => $row->currency,
                        'subtotal_minor' => (int) $row->subtotal_minor, 'tax_minor' => (int) $row->tax_minor, 'total_minor' => (int) $row->total_minor,
                        'issued_at' => (new DateTimeImmutable($row->issued_at))->format(DATE_ATOM),
                        'node_id' => $hasArtifact ? $node : null, 'revision_id' => $hasArtifact ? $revision : null,
                        'blob_ref' => $hasArtifact ? $blob : null,
                    ];
                })->all(),
                'next_cursor' => $rows->count() > $payload['limit'] ? (string) $page->last()->id : null,
            ]]);
        });
    }

    /** Resolve the owner profile from the already authenticated scope. The requested account is only a selector. */
    public static function account(Connection $db, OperationRequest $request, ?string $requestedAccount = null): array
    {
        $owner = $request->scope['type'];
        $id = $request->scope['id'];
        if (! in_array($owner, ['school', 'ministry'], true) || $id === null || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $profile = $db->table('commerce.bil_billing_profiles as p')
            ->join('commerce.bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where(['e.owner_type' => $owner, 'e.owner_id' => $id, 'p.is_default' => true])
            ->whereNull('p.archived_at')->first(['p.billium_account_ref', 'e.inn']);
        if ($profile === null || $profile->billium_account_ref === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($requestedAccount !== null && ! in_array($requestedAccount, [$profile->billium_account_ref, $owner.':'.$id], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST) {
            $rust = app(EdufyBilliumRustConfig::class);

            return ['seller:'.$owner.':'.$id, $rust->environment, $rust->installationRef, $profile];
        }
        $installation = config('billium.installation_ref');
        $environment = config('edufy-billing-host.environment');
        if (! is_string($installation) || $installation === '' || ! in_array($environment, ['test', 'live'], true)) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return ['seller:'.$owner.':'.$id, $environment, $installation, $profile];
    }
}
