<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Workspace\Live\StudentWireRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class StorefrontBffController
{
    public function __construct(private StudentWireRelay $wire) {}

    public function catalog(Request $request): JsonResponse
    {
        return $this->call($request, 'catalog', ['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
    }

    public function cart(Request $request): JsonResponse
    {
        if ($request->isMethod('GET')) {
            return $this->call($request, 'cart', ['cart_id' => ['required', 'uuid']]);
        }

        return $this->call($request, 'cart', [
            'cart_id' => ['sometimes', 'uuid'], 'student_id' => ['sometimes', 'uuid'],
            'lines' => ['sometimes', 'array', 'max:100'],
            'lines.*' => ['array:sellable_ref,quantity'],
            'lines.*.sellable_ref' => ['required', 'string'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'billing_address' => ['sometimes', 'array'], 'shipping_address' => ['sometimes', 'array'],
            'delivery_method' => ['sometimes', 'string', 'max:64'],
        ]);
    }

    public function checkout(Request $request): JsonResponse
    {
        return $this->call($request, 'checkout', [
            'cart_id' => ['required', 'uuid'], 'expected_total_minor' => ['required', 'integer', 'min:0'],
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        return $this->call($request, 'orders', ['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
    }

    private function call(Request $request, string $method, array $rules): JsonResponse
    {
        $payload = $request->validate($rules + ['school_id' => ['sometimes', 'uuid'], 'operation_id' => ['sometimes', 'uuid']]);
        $schoolId = $payload['school_id'] ?? null;
        $operationId = $payload['operation_id'] ?? null;
        unset($payload['school_id'], $payload['operation_id']);

        foreach (['limit', 'expected_total_minor'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = (int) $payload[$field];
            }
        }
        foreach ($payload['lines'] ?? [] as $index => $line) {
            $payload['lines'][$index]['quantity'] = (int) $line['quantity'];
        }
        $reply = $this->wire->call('commerce.storefront.'.$method, $payload, $schoolId, operationId: $operationId);
        if ($method === 'checkout' && $reply['status'] === 200) {
            $reply['body']['action_url'] = $this->actionUrl($schoolId, $reply['body']['order_ids']);
        }

        return response()->json($reply['body'], $reply['status']);
    }

    private function actionUrl(?string $schoolId, array $orderIds): ?string
    {
        // Checkout schedules payment through the Commerce outbox. The owner exposes the gateway URL on orders.
        $orders = $this->wire->call('commerce.storefront.orders', ['limit' => 100], $schoolId);
        foreach ($orders['body']['orders'] ?? [] as $order) {
            if (in_array($order['id'], $orderIds, true) && isset($order['action_url'])) {
                return $order['action_url'];
            }
        }

        return null;
    }
}
