<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/*
 | Cash to the courier above the shop's limit needs the owner's yes.
 |
 | The courier hands the goods over before any money is seen, so a large
 | one is a risk somebody has to accept by name. Every way an order becomes
 | completed passes through guard(), which is where the rule lives.
 */
class CashApproval
{
    public const PAYMENT = 'cash';

    public const DELIVERY = 'courier';

    public function limit(): float
    {
        return max(0.0, (float) config('shop.cash_approval_limit', 0));
    }

    public function applies(Order $order): bool
    {
        $limit = $this->limit();

        return $limit > 0
            && $order->payment === self::PAYMENT
            && $order->delivery === self::DELIVERY
            && (float) $order->total > $limit;
    }

    /* An approval covers the amount it was given for; an order grown since
       has to be looked at again. */
    public function approved(Order $order): bool
    {
        return $order->cash_approved_at !== null
            && (float) $order->total <= (float) $order->cash_approved_total;
    }

    public function needed(Order $order): bool
    {
        return $this->applies($order) && ! $this->approved($order);
    }

    /* The open orders waiting for the owner, for the list's chip. */
    public function waiting(Builder $query): Builder
    {
        $limit = $this->limit();

        if ($limit <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('payment', self::PAYMENT)
            ->where('delivery', self::DELIVERY)
            ->whereNotIn('status', Order::ARCHIVED)
            ->where('total', '>', $limit)
            ->where(fn (Builder $q) => $q->whereNull('cash_approved_at')
                ->orWhereColumn('total', '>', 'cash_approved_total'));
    }

    /* Call with the row locked: the caller is about to change its status. */
    public function approve(Order $order, User $by): void
    {
        $order->forceFill([
            'cash_approved_at' => now(),
            'cash_approved_by' => $by->id,
            'cash_approved_total' => $order->total,
        ])->save();

        $order->events()->create([
            'user_id' => $by->id,
            'type' => 'note',
            'note' => __('admin.cash_approval_given', ['amount' => money($order->total)]),
        ]);
    }

    /*
     | Stops an operator closing an unapproved order. The owner closing one
     | is the yes itself, so it is recorded on the way through rather than
     | asking for a second click.
     */
    public function guard(Order $order, string $to, ?User $by): void
    {
        if ($to !== Order::COMPLETED || ! $this->needed($order)) {
            return;
        }

        if ($by?->isAdmin()) {
            $this->approve($order, $by);

            return;
        }

        throw ValidationException::withMessages(['cashApproval' => __('admin.cash_approval_required', [
            'number' => $order->number,
            'limit' => money($this->limit()),
        ])]);
    }
}
