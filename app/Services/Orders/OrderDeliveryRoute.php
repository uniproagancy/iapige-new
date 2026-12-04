<?php

namespace App\Services\Orders;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

class OrderDeliveryRoute
{
    public const EVENT = 'delivery_route_selected';

    public static function selectedFor(Order $order): string
    {
        if ($order->delivery !== 'courier') {
            return '';
        }
        if ($order->is_regional) {
            return 'postal';
        }
        if (in_array($order->status, [Order::COMPLETED, Order::CANCELLED], true)) {
            return 'courier';
        }

        return self::lastSelection($order) === 'courier' ? 'courier' : '';
    }

    /** The caller holds the order lock or has just created the order. */
    public static function confirm(Order $order, string $route, ?int $userId): bool
    {
        $before = self::selectedFor($order);
        if ($before === $route && self::lastSelection($order) === $route) {
            return false;
        }

        $postal = $route === 'postal';
        if ((bool) $order->is_regional !== $postal) {
            $order->update(['is_regional' => $postal]);
        }

        $label = __('order_delivery_route.'.$route);
        $order->events()->create([
            'user_id' => $userId,
            'type' => self::EVENT,
            'from' => $before ?: null,
            'to' => $route,
            'note' => $before !== '' && $before !== $route
                ? __('order_delivery_route.updated', ['from' => __('order_delivery_route.'.$before), 'to' => $label])
                : __('order_delivery_route.selected', ['route' => $label]),
        ]);

        return true;
    }

    public static function requireForCompletion(Order $order, bool $includeNumber = false): void
    {
        if ($order->delivery === 'courier' && self::selectedFor($order) === '') {
            throw ValidationException::withMessages(['deliveryRoute' => $includeNumber
                ? __('order_delivery_route.required_order', ['number' => $order->number])
                : __('order_delivery_route.required')]);
        }
    }

    private static function lastSelection(Order $order): ?string
    {
        return $order->events()->where('type', self::EVENT)->latest('id')->value('to');
    }
}
