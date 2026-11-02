<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Binds the files owner contract onto WireKernel. The service bearer is not an object permission. */
final class FilesWireController extends Controller
{
    public function __construct(private readonly WireKernel $kernel) {}

    public function __invoke(Request $request): JsonResponse
    {
        $diagnostic = getenv('EDUFY_GDET_DIAGNOSTIC') === '1' && getenv('APP_ENV') === 'testing'
            && getenv('EDUFY_TEST_SERVICE') === 'files' && $request->getPathInfo() === '/internal/v1/attachments/prepare';
        $started = hrtime(true);
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }
        $response = $this->kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());
        if ($diagnostic) {
            $input = json_decode($request->getContent(), true);
            $id = is_array($input) ? ($input['operation_id'] ?? null) : null;
            $id = is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id) === 1 ? $id : null;
            error_log('gdet.files.result '.json_encode([
                'operation_id' => $id, 'phase' => 'files_prepare', 'status' => $response->status,
                'code' => $response->body['code'] ?? null,
                'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
            ], JSON_THROW_ON_ERROR));
        }

        return new JsonResponse($response->body, $response->status, $response->headers);
    }
}
