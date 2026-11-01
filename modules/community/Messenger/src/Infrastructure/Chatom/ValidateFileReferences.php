<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Messenger\Application\Ports\Files\FileReferenceVisibility;

/** Current owner reads happen in Validate, before native SQL locks. */
final readonly class ValidateFileReferences implements Stage
{
    public function __construct(private FileReferenceVisibility $files) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof MessageContentData) {
            return;
        }
        $ids = [];

        try {
            foreach ($command->content()?->extensionNodes() ?? [] as $attrs) {
                if (($attrs['ext'] ?? null) === FileReferenceCodec::SLUG) {
                    $ids[] = FileReferenceCodec::payload($attrs)->fileId;
                }
            }
        } catch (NodePayloadException) {
            throw new MessageRejectedException(RejectionCode::ContentInvalid);
        }

        if ($ids === []) {
            return;
        }

        if ($context->actor()->type !== 'account' || count($ids) > 10 || count(array_unique($ids)) !== count($ids)) {
            throw new MessageRejectedException(RejectionCode::AttachmentNotValidated);
        }
        $approvals = $command instanceof MessagePipeData ? ($command->contributions()[ApprovedHeldFiles::KEY] ?? []) : [];

        if ($approvals !== []) {
            if (count($approvals) !== 1 || ! $approvals[0] instanceof ApprovedHeldFiles) {
                throw new MessageRejectedException(RejectionCode::AttachmentNotValidated);
            }
            $approvals[0]->assertFor($context, $command);

            return;
        }
        $grants = $this->files->visible(accountId: $context->actor()->id, fileIds: $ids);
        foreach ($ids as $id) {
            if (($grants[$id] ?? false) !== true) {
                throw new MessageRejectedException(RejectionCode::AttachmentNotValidated);
            }
        }
    }
}
