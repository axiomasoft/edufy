<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Application\Reporting\ContingentExportPublisher;
use Government\Domain\Models\GovContingentExport;

/**
 * C2.2: government.visibility.check (consumer: files). Files asks before every attach and download of a Government
 * object's file; the answer is decided now. contingent_export: the school is still under the export's ministry and
 * the account holds the ministry export permission. Any other type, a missing export or another school: not visible.
 */
final readonly class VisibilityWireHandlers
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private ContingentExportPublisher $exports) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->scope['id'] ?? null;
        if ($request->scope['type'] !== 'government' || ! is_string($schoolId) || preg_match(self::UUID, $schoolId) !== 1) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'government.school_scope_required']]);
        }
        $visible = (string) $request->payload['object_type'] === GovContingentExport::OBJECT_TYPE
            && $this->exports->mayDownload($schoolId, (string) $request->payload['object_id'], (string) $request->payload['account_id']);

        return new HandlerResult(['result' => ['visible' => $visible, 'revision' => 1]]);
    }
}
