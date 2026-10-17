<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Vetting\ReviewerActorContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class ReviewerAdmissionController extends Controller
{
    public function __construct(private readonly ReviewerAdmissionHandlers $handlers, private readonly TenantContext $tenant) {}

    public function __invoke(Request $request): JsonResponse
    {
        $context = null;
        try {
            // Check the unflattened list. A proxy-combined duplicate is also forbidden.
            $values = $request->headers->all('X-Edufy-Files-Actor-Credential');
            $f = $values[0] ?? null;
            if (count($values) !== 1 || ! is_string($f) || strlen($f) < 1 || strlen($f) > 4096
                || trim($f) === '' || preg_match('/[\x00-\x20\x7f,]/', $f) === 1) {
                return new JsonResponse(['code' => 'forbidden', 'operation_id' => null, 'correlation_id' => null,
                    'retryable' => false, 'outcome' => 'not_applied', 'details' => []], 403, ['Cache-Control' => 'no-store']);
            }
            $body = json_decode($request->getContent(), true);
            $g = is_array($body) && is_string($body['actor_credential'] ?? null) ? $body['actor_credential'] : null;
            $context = new ReviewerActorContext($g, $f);
            $headers = [];
            // This dedicated transport only needs the service bearer. F is never flattened or copied into generic headers.
            $authorization = $request->headers->all('Authorization');
            if (count($authorization) === 1) {
                $headers['authorization'] = $authorization[0];
            }
            $response = $this->tenant->runFor(TenantKey::platform(), fn () => $this->handlers->kernel($context)
                ->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent()));

            return new JsonResponse($response->body, $response->status, $response->headers + ['Cache-Control' => 'no-store']);
        } finally {
            $context?->clear();
            unset($context, $g, $f, $body, $headers);
        }
    }
}
