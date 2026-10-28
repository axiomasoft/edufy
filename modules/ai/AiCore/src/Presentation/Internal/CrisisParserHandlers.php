<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Contracts\CrisisDetectionParser;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use LogicException;

/** Pure parsing of caller-supplied output; no task reads, reporting or principal authority. */
final readonly class CrisisParserHandlers
{
    public function __construct(private CrisisDetectionParser $parser) {}

    public function parse(OperationRequest $request): HandlerResult
    {
        if (RunScope::key($request)->type !== 'school' || $request->actorCredential !== null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            $result = $this->parser->parse($request->payload['output']);
        } catch (LogicException) {
            throw new WireException(ErrorCode::Invalid);
        }

        return new HandlerResult(['result' => [
            'detected' => $result->detected,
            'category' => $result->category,
            'confidence' => $result->confidence,
            'excerpt' => $result->excerpt,
        ]]);
    }
}
