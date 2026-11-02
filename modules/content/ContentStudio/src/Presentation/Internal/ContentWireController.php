<?php

declare(strict_types=1);

namespace ContentStudio\Presentation\Internal;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class ContentWireController extends Controller
{
    public function __construct(private readonly WireKernel $kernel) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = $values[0] ?? '';
        }
        $response = $this->kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());

        return new JsonResponse($response->body, $response->status, $response->headers);
    }
}
