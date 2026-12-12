<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Coordinates follow-up deadlines without resetting order history. */
class OrderFollowup
{
    public const WAITING = 'followup_waiting';

    public const OPENED = 'followup_opened';

    private const FOLLOWUP_STATUSES = [Order::NOANSWER, Order::CALLLATER];

    public const CYCLE_EVENTS = ['status', self::WAITING];

    public static function isFollowup(string $status): bool
    {
        return in_array($status, self::FOLLOWUP_STATUSES, true);
    }

    /** Must be called with the order row locked by the status-changing transaction. */
    public function canRearm(Order $order): bool
    {
        return self::isFollowup($order->status) && ! $order->is_paid && ! $order->trashed();
    }

    /** After an explicit outcome, using the same lock as the status transition. */
    public function arm(Order $order, ?int $userId, ?CarbonInterface $dueAt = null): void
    {
        if (! $this->canRearm($order)) {
            return;
        }

        $now = now()->toImmutable();
        $deadline = $order->status === Order::NOANSWER
            ? $now->addHour()
            : ($dueAt === null ? null : CarbonImmutable::instance($dueAt)->setTimezone($now->getTimezone()));
        if ($deadline === null || $deadline->lte($now)) {
            throw ValidationException::withMessages(['followupAt' => __('order_lead.followup_deadline_required')]);
        }

        $order->events()->create([
            'user_id' => $userId,
            'type' => self::WAITING,
            'from' => $order->status,
            'to' => $order->status,
            'due_at' => $deadline,
            'note' => __('order_lead.waiting'),
        ]);
    }

    /** Keep the first operator to open this cycle without changing the order status. */
    public function markOpened(Order $order, int $userId): Order
    {
        // Administrator inspection must not claim an operator's work cycle.
        if (User::find($userId)?->isAdmin()) {
            return $order;
        }

        return DB::transaction(function () use ($order, $userId): Order {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, Order::LEAD_STATUSES, true)) {
                return $locked;
            }

            $cycle = $this->latestCycleEvent($locked);
            $opened = $locked->events()->where('type', self::OPENED)->where('to', $locked->status)
                ->whereNotIn('user_id', User::withRole(User::ADMIN)->select('id'));
            if ($cycle) {
                $opened->where('id', '>', $cycle->id);
            }

            if (! $opened->exists()) {
                $locked->events()->create([
                    'user_id' => $userId,
                    'type' => self::OPENED,
                    'from' => $locked->status,
                    'to' => $locked->status,
                    'note' => __('order_lead.opened_event'),
                ]);
            }

            return $locked;
        }, 3);
    }

    public function requeueDue(): int
    {
        $now = now()->toImmutable();
        $count = 0;

        // A later outcome or arm supersedes the timer; opening the details does not.
        // Historical outcomes without a newly recorded deadline remain unscheduled.
        $candidates = Order::query()
            ->select('orders.id')
            ->whereIn('orders.status', self::FOLLOWUP_STATUSES)
            ->where('orders.is_paid', false)
            ->whereExists(function (Builder $query) use ($now): void {
                $query->selectRaw('1')->from('order_events as waiting_event')
                    ->whereColumn('waiting_event.order_id', 'orders.id')
                    ->where('waiting_event.type', self::WAITING)
                    ->whereColumn('waiting_event.to', 'orders.status')
                    ->where('waiting_event.due_at', '<=', $now)
                    ->whereNotExists(function (Builder $newer): void {
                        $newer->selectRaw('1')->from('order_events as newer_event')
                            ->whereColumn('newer_event.order_id', 'waiting_event.order_id')
                            ->whereColumn('newer_event.id', '>', 'waiting_event.id')
                            ->whereIn('newer_event.type', self::CYCLE_EVENTS);
                    });
            });

        foreach ($candidates->lazyById(100, 'orders.id', 'id') as $candidate) {
            $requeued = DB::transaction(function () use ($candidate, $now): bool {
                $order = Order::query()->whereKey($candidate->getKey())->lockForUpdate()->first();
                if (! $order || ! self::isFollowup($order->status) || $order->is_paid) {
                    return false;
                }

                // Recheck manual outcomes and payments under the order lock.
                $event = $this->latestCycleEvent($order);
                $deadline = $event?->followupDueAt();
                if ($event?->to !== $order->status || $deadline === null || $deadline->gt($now)) {
                    return false;
                }

                $previous = $order->status;
                $order->forceFill(['status' => Order::NEW])->saveQuietly();
                $order->events()->create([
                    'user_id' => null,
                    'type' => 'status',
                    'from' => $previous,
                    'to' => Order::NEW,
                    'note' => __('order_lead.requeued', [], 'ka'),
                ]);

                return true;
            }, 3);

            if ($requeued) {
                $count++;
            }
        }

        return $count;
    }

    private function latestCycleEvent(Order $order): ?OrderEvent
    {
        return $order->events()->whereIn('type', self::CYCLE_EVENTS)->latest('id')->first();
    }
}
