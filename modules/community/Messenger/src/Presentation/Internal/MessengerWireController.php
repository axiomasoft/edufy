<?php

declare(strict_types=1);

namespace Messenger\Presentation\Internal;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class MessengerWireController extends Controller
{
    public function __construct(private readonly WireKernel $kernel) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = $values[0] ?? '';
        }
        $response = $this->kernel->handle(method: $request->method(), path: $request->getPathInfo(),
            headers: $headers, body: $request->getContent());

        return new JsonResponse(data: $response->body, status: $response->status, headers: $response->headers);
    }
}
