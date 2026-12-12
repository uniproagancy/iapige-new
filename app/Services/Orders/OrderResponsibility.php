<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Sales attribution is separate from the historical actor who completed an order. */
class OrderResponsibility
{
    public const EVENT = 'responsible_operator';

    public static function idSql(?string $completionAlias = null, string $orderAlias = 'orders'): string
    {
        foreach (array_filter([$completionAlias, $orderAlias]) as $alias) {
            if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/D', $alias)) {
                throw new InvalidArgumentException('Invalid responsibility query alias.');
            }
        }
        $override = "(SELECT CAST(responsible_event.`to` AS SIGNED INTEGER) FROM order_events AS responsible_event WHERE responsible_event.order_id = {$orderAlias}.id AND responsible_event.type = '".self::EVENT."' ORDER BY responsible_event.id DESC LIMIT 1)";
        $fallback = $completionAlias === null
            ? "(SELECT responsible_completion.user_id FROM order_events AS responsible_completion WHERE responsible_completion.order_id = {$orderAlias}.id AND responsible_completion.type = 'status' AND responsible_completion.`to` = 'completed' ORDER BY responsible_completion.id DESC LIMIT 1)"
            : $completionAlias.'.user_id';

        return 'COALESCE('.$override.', '.$fallback.')';
    }

    /** @return array{id:?int,name:?string,version:string,source:string} */
    public function details(Order|int $order): array
    {
        $order = $order instanceof Order ? $order : Order::withTrashed()->findOrFail($order);

        return $this->forOrders([$order])[$order->id];
    }

    /** @return array<int,array{id:?int,name:?string,version:string,source:string}> */
    public function forOrders(iterable $orders): array
    {
        $ids = collect($orders)->filter(fn ($order) => $order instanceof Order && $order->getKey())
            ->map(fn (Order $order): int => (int) $order->id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $overrides = $this->latestEvents($ids, self::EVENT);
        $completions = $this->latestEvents($ids, 'status');
        $operatorIds = [];
        foreach ($ids as $id) {
            $operator = $overrides->get($id)?->to ?? $completions->get($id)?->user_id;
            if ($operator !== null) {
                $operatorIds[] = (int) $operator;
            }
        }
        $names = collect();
        foreach (array_chunk(array_unique($operatorIds), 500) as $chunk) {
            $names = $names->union(User::whereKey($chunk)->pluck('name', 'id'));
        }
        $result = [];
        foreach ($ids as $id) {
            $override = $overrides->get($id);
            $completion = $completions->get($id);
            $operator = $override?->to ?? $completion?->user_id;
            $operator = $operator === null ? null : (int) $operator;
            $result[$id] = ['id' => $operator,
                'name' => $operator === null ? null : ($names->get($operator) ?? __('operator_sales.former_operator').' #'.$operator),
                'version' => hash('sha256', json_encode([$id, $override?->id, $completion?->id, $operator], JSON_THROW_ON_ERROR)),
                'source' => $override ? 'override' : 'completion'];
        }

        return $result;
    }

    public function assign(int $orderId, int $staffId, User $actor, string $expectedVersion): Order
    {
        $current = User::find($actor->id);
        if (! $current?->isAdmin()) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($orderId, $staffId, $current, $expectedVersion): Order {
            $order = Order::withTrashed()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($order->trashed()) {
                $this->invalid('unavailable');
            }
            $staff = User::find($staffId);
            if (! $staff?->isStaff()) {
                $this->invalid('invalid_operator');
            }
            $before = $this->details($order);
            if (! hash_equals($before['version'], $expectedVersion)) {
                $this->invalid('changed');
            }
            if ($before['id'] === $staffId) {
                return $order;
            }
            $order->events()->create(['type' => self::EVENT, 'user_id' => $current->id,
                'from' => $before['id'] === null ? null : (string) $before['id'], 'to' => (string) $staffId,
                'note' => __('admin_order_edit.events.responsible_changed', ['from' => $before['name'] ?? '—', 'to' => $staff->name])]);

            return $order;
        }, 3);
    }

    private function latestEvents(array $ids, string $type): Collection
    {
        $result = collect();
        foreach (array_chunk($ids, 500) as $chunk) {
            $latest = OrderEvent::query()->whereIn('order_id', $chunk)->where('type', $type)
                ->when($type === 'status', fn ($query) => $query->where('to', Order::COMPLETED))
                ->selectRaw('MAX(id)')->groupBy('order_id');
            foreach (OrderEvent::query()->whereIn('id', $latest)->get(['id', 'order_id', 'user_id', 'to']) as $event) {
                $result->put((int) $event->order_id, $event);
            }
        }

        return $result;
    }

    private function invalid(string $key): never
    {
        throw ValidationException::withMessages(['responsibleAgentId' => __('admin_order_edit.'.$key)]);
    }
}
