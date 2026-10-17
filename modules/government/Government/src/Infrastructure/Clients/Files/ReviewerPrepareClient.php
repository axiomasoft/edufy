<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Files;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Domain\Models\VettingApprovalIntent;
use SensitiveParameter;

final readonly class ReviewerPrepareClient
{
    public function __construct(private WireClient $files) {}

    public static function scope(string $ministry): array
    {
        return ['type' => 'ministry', 'owner' => 'files', 'id' => $ministry, 'purpose' => 'attachments.prepare'];
    }

    public static function payload(array $versions, string $verification): array
    {
        return ['file_version_ids' => $versions, 'target_type' => 'ministry_staff_verification', 'target_id' => $verification];
    }

    /** The existing wire input hash, with sorted object keys; tracing and credentials are excluded. */
    public static function inputHash(array $versions, string $verification, string $ministry, int $revision): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($canonical, $value);
            }

            return $value;
        };

        return hash('sha256', json_encode($canonical(['operation' => 'files.attachments.prepare',
            'scope' => self::scope($ministry), 'payload' => self::payload($versions, $verification),
            'expected_revision' => $revision]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function prepare(VettingApprovalIntent $intent, #[SensitiveParameter] ReviewerActorContext $actor, string $correlation): array
    {
        return $this->call('files.attachments.prepare', $intent, $actor, $correlation,
            self::payload($intent->file_version_ids, $intent->verification_id));
    }

    public function status(VettingApprovalIntent $intent, #[SensitiveParameter] ReviewerActorContext $actor, string $correlation): array
    {
        return $this->call('files.attachments.status', $intent, $actor, $correlation,
            ['prepared_operation_id' => $intent->prepared_operation_id, 'target_type' => 'ministry_staff_verification', 'target_id' => $intent->verification_id]);
    }

    private function call(string $operation, VettingApprovalIntent $intent, #[SensitiveParameter] ReviewerActorContext $actor, string $correlation, array $payload): array
    {
        VettingOwnerReads::outsideTransaction();
        $prepare = $operation === 'files.attachments.prepare';
        $result = $this->files->call($operation, $payload, new CallContext(
            $prepare ? $intent->prepared_operation_id : CallContext::uuid(), $correlation,
            self::scope($intent->ministry_id), $actor->files(), $intent->operation_id,
            $prepare ? $intent->basis_revision : null));
        if (! $result->ok()) {
            $error = $result->error;
            throw new WireException($error === null || $error->clientOnly() ? ErrorCode::Unavailable : $error, outcome: $result->outcome);
        }

        return $result->data['result'];
    }
}
