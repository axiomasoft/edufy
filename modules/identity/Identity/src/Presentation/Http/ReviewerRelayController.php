<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Identity\Application\ReviewerRelay\RelayReviewerApproval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Also wraps the relay's web/CSRF middleware, so failures never render sensitive request diagnostics. */
final class ReviewerRelayController extends Controller
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! str_starts_with($request->getPathInfo(), '/identity/government/vetting/')) {
            return $next($request);
        }
        try {
            $response = $next($request);
        } catch (WireException $error) {
            $response = new JsonResponse(['code' => $error->error->value, 'outcome' => ($error->outcome ?? $error->error->defaultOutcome())->value], $error->error->http() ?? 503);
        } catch (Throwable) {
            $response = new JsonResponse(['code' => 'unavailable', 'outcome' => 'not_applied'], 503);
        }
        // Laravel's routing pipeline can render middleware exceptions before they reach this wrapper.
        if ($response->getStatusCode() === 419) {
            $response = new JsonResponse(['code' => 'csrf', 'outcome' => 'not_applied'], 419);
        } elseif ($response->getStatusCode() >= 500 && (! $response instanceof JsonResponse || ! isset($response->getData(true)['code']))) {
            $response = new JsonResponse(['code' => 'unavailable', 'outcome' => 'not_applied'], 503);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function approve(Request $request): JsonResponse
    {
        return $this->relay($request, false);
    }

    public function status(Request $request): JsonResponse
    {
        return $this->relay($request, true);
    }

    private function relay(Request $request, bool $status): JsonResponse
    {
        try {
            return $this->invokeRelay($request, $status);
        } catch (WireException $error) {
            return new JsonResponse(['code' => $error->error->value, 'outcome' => ($error->outcome ?? $error->error->defaultOutcome())->value], $error->error->http() ?? 503);
        } catch (Throwable) {
            return new JsonResponse(['code' => 'unavailable', 'outcome' => 'not_applied'], 503);
        }
    }

    private function invokeRelay(Request $request, bool $status): JsonResponse
    {
        if (! $request->isJson() || $request->query->count() !== 0
            || $request->headers->has('X-Edufy-Files-Actor-Credential') || $request->headers->has('Authorization')) {
            throw new WireException(ErrorCode::Invalid);
        }
        $input = json_decode($request->getContent(), true);
        if (! is_array($input) || array_is_list($input)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $result = app(RelayReviewerApproval::class)->execute($request->session(), $input, $status);
        if ($result->ok()) {
            return new JsonResponse(['operation_id' => $result->operationId, 'status' => $result->status,
                'revision' => $result->revision, 'data' => $result->data], $result->httpStatus);
        }

        return new JsonResponse(['operation_id' => $result->operationId, 'code' => $result->error?->value,
            'outcome' => $result->outcome->value, 'retryable' => $result->retryable], $result->httpStatus ?? 503);
    }
}
