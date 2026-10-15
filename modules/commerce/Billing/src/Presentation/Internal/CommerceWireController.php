<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** C4.1: binds the commerce owner contract (contracts/commerce/http/v1) onto WireKernel. The service bearer is not an actor credential. */
final class CommerceWireController extends Controller
{
    public function __construct(private readonly WireKernel $kernel) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }
        $response = $this->kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());

        return new JsonResponse($response->body, $response->status, $response->headers);
    }
}
