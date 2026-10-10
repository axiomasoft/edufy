<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Binds the identity owner contract onto WireKernel. The service bearer is not the actor credential. */
final class IdentityWireController extends Controller
{
    public function __construct(private readonly WireKernel $kernel) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }
        $accountId = $request->hasSession() ? $request->session()->get('identity_account_id') : null;
        app()->instance('identity.wire.session', [
            'id' => $request->hasSession() ? $request->session()->getId() : null,
            'account_id' => is_string($accountId) ? $accountId : null,
        ]);
        $response = $this->kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());

        return new JsonResponse($response->body, $response->status, $response->headers);
    }
}
