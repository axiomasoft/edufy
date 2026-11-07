<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/** @internal Pure Files preparation input shared by intent binding and the owner transport. */
final class PreparedAttachmentInput
{
    /**
     * @param  list<string>  $fileVersionIds
     */
    public function __construct(
        public readonly string $operationId = '',
        public readonly array $fileVersionIds = [],
        public readonly int $revision = 0,
        public readonly int $expiresAt = 0,
    ) {}

    public static function scope(string $ministry): array
    {
        return ['type' => 'ministry', 'owner' => 'files', 'id' => $ministry, 'purpose' => 'attachments.prepare'];
    }

    public static function payload(array $versions, string $verification): array
    {
        return ['file_version_ids' => $versions, 'target_type' => 'ministry_staff_verification', 'target_id' => $verification];
    }

    /** The existing wire input hash, with sorted object keys; tracing and credentials are excluded. */
    public static function hash(array $versions, string $verification, string $ministry, int $revision): string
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
}
