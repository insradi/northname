<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Orders\ApiOrders;
use App\Api\Reply;
use App\Api\Resources\OrderResource;
use App\Enums\ApiErrorCode;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Orders through the customer API (P74, App\Api\Orders\ApiOrders).
 */
class OrderController
{
    public function __construct(private readonly ApiOrders $orders) {}

    public function index(ApiCall $call): JsonResponse
    {
        $status = $call->query['status'] ?? null;
        $query = $call->account->orders()->with('items')->orderByDesc('id');

        if (is_string($status)) {
            $query->where('status', $status);
        }

        return Reply::page($call, $query, OrderResource::of(...));
    }

    public function show(ApiCall $call, string $order): JsonResponse
    {
        $found = Str::isUuid($order) ? $call->account->orders()->where('uuid', $order)->first() : null;

        return Reply::with(OrderResource::of($found ?? throw new ApiProblem(ApiErrorCode::NotFound, 'There is no such order in this account.')));
    }

    public function register(Request $request, ApiCall $call): JsonResponse
    {
        return self::placed($this->orders->register($call, $request->ip()));
    }

    public function renew(Request $request, ApiCall $call): JsonResponse
    {
        return self::placed($this->orders->renew($call, $request->ip()));
    }

    public function transfer(Request $request, ApiCall $call): JsonResponse
    {
        return self::placed($this->orders->transfer($call, $request->ip()));
    }

    private static function placed(Order $order): JsonResponse
    {
        return Reply::with(OrderResource::of($order->refresh()->load('items')), 201);
    }
}
