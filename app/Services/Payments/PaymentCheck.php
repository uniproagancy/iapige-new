<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Support\Redact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 | Asking the bank where an order's payment stands, by hand. The callback and
 | the five-minute sweeper ask the same question on their own; this is for the
 | moment somebody is looking at an order and needs to know now.
 |
 | It answers in words the admin can show, because every caller shows them.
 */
class PaymentCheck
{
    public function __construct(protected PaymentManager $payments) {}

    public function ask(Order $order): array
    {
        $order = $order->fresh();
        if (! $order || $order->status === Order::CANCELLED) {
            return $this->no(__('admin.pay_no_transaction'));
        }

        return $this->askAttempt($order, app(InstallmentBankReply::class)->latestTransaction($order));
    }

    private function askAttempt(Order $order, ?PaymentTransaction $transaction): array
    {
        if (! $transaction) {
            return $this->no(__('admin.pay_no_transaction'));
        }

        if (! $this->payments->has($transaction->driver)) {
            return $this->no(__('admin.pay_no_driver', ['driver' => $transaction->driver]));
        }

        $provider = $this->payments->driver($transaction->driver);
        $checked = clone $transaction;
        $active = in_array($transaction->status, [PaymentTransaction::PENDING, PaymentTransaction::FAILED], true);
        try {
            // Some providers expose a read-only refresh for already paid or
            // historical attempts. Never settle such an informational lookup.
            if ((! $active || $order->is_paid) && is_callable([$provider, 'refreshBankReply'])) {
                $provider->refreshBankReply($transaction);

                return $this->lastReply($order, $transaction->fresh());
            }
            if (! $active) {
                return $this->lastReply($order, $transaction);
            }

            $paid = $provider->confirm($transaction);
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('manual check failed', [
                'order' => $order->number,
                'driver' => $transaction->driver,
                'error' => Redact::secrets($e->getMessage()),
            ]);

            /* Not a refusal — the bank simply did not answer. */
            return $this->no(__('admin.pay_check_failed'));
        }

        if ($paid) {
            if (! $this->settleCurrentAttempt($order, $checked)) {
                return $this->no(__('admin.pay_check_failed'));
            }

            return ['paid' => true, 'message' => __('admin.pay_confirmed'), 'type' => 'success'];
        }

        return $this->lastReply($order, $transaction->fresh());
    }

    private function lastReply(Order $order, PaymentTransaction $transaction): array
    {
        if (InstallmentBankStatus::supportsReplyDriver($transaction->driver)) {
            $bankStatus = InstallmentBankStatus::fromTransaction($transaction, $order->number);

            return $this->no($bankStatus !== null
                ? __('installment_bank.last_reply', ['status' => InstallmentBankStatus::labelFor($bankStatus, $transaction)])
                : __('admin.pay_not_yet'));
        }

        if (in_array($transaction->status, [PaymentTransaction::CANCELLED, PaymentTransaction::FAILED], true)) {
            return $this->no(__('admin.pay_refused'));
        }

        return $this->no(__('admin.pay_not_yet'));
    }

    private function settleCurrentAttempt(Order $checkedOrder, PaymentTransaction $checked): bool
    {
        $order = $checkedOrder->fresh();
        if (! $this->sameCurrentAttempt($order, $checkedOrder, $checked)) {
            return false;
        }
        $current = $checked->fresh();
        if (! $current || ! in_array($current->status, [PaymentTransaction::PENDING, PaymentTransaction::FAILED], true)
            || ! $this->sameReference($current, $checked)) {
            return false;
        }

        // Keep settlement's own transaction and post-commit hooks unchanged.
        // An already recorded payment must not emit another Purchase.
        if (! $order->is_paid) {
            $current->setRelation('order', $order);
            $this->payments->settle($current, true);
        }

        return true;
    }

    private function sameCurrentAttempt(?Order $order, Order $checkedOrder, PaymentTransaction $checked): bool
    {
        if (! $order || $order->status === Order::CANCELLED
            || $order->payment !== $checkedOrder->payment || $order->number !== $checkedOrder->number) {
            return false;
        }
        $latest = app(InstallmentBankReply::class)->latestTransaction($order);

        return $latest !== null && (int) $latest->getKey() === (int) $checked->getKey()
            && $this->sameReference($latest, $checked);
    }

    private function sameReference(PaymentTransaction $current, PaymentTransaction $checked): bool
    {
        return (int) $current->order_id === (int) $checked->order_id
            && $current->driver === $checked->driver
            && $current->external_id === $checked->external_id
            && data_get($current->request, 'installment_type') === data_get($checked->request, 'installment_type');
    }

    /*
     | Letting an unfinished attempt go, so that pressing pay again opens a
     | fresh application at the bank instead of meeting the guard that keeps
     | two of them from being open at once.
     |
     | The bank is asked first and always. An attempt it says was paid is
     | settled and never let go; one it has not answered for is let go only
     | because somebody asked for a new one, and the going is written into the
     | order's history so it can be read later.
     */
    public function release(Order $order): array
    {
        $order = $order->fresh();
        if (! $order || $order->status === Order::CANCELLED) {
            return $this->no(__('admin.pay_no_transaction'));
        }
        $transaction = app(InstallmentBankReply::class)->latestTransaction($order);
        $checked = $transaction ? clone $transaction : null;
        $answer = $this->askAttempt($order, $transaction);

        if ($answer['paid']) {
            return $answer;
        }

        /* The bank did not answer at all -- no driver, no reply. Nothing is
           let go on a silence. */
        if (! $transaction || in_array($answer['message'], [__('admin.pay_check_failed'), __('admin.pay_no_driver', ['driver' => $transaction->driver])], true)) {
            return $answer;
        }

        $released = DB::transaction(function () use ($order, $checked): bool {
            // Match PaymentManager::settle()'s transaction -> order lock order.
            $pending = PaymentTransaction::query()->whereKey($checked->getKey())->lockForUpdate()->first();
            $currentOrder = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();
            if (! $this->sameCurrentAttempt($currentOrder, $order, $checked) || $currentOrder->is_paid) {
                return false;
            }
            if (! $pending || $pending->status !== PaymentTransaction::PENDING || ! $this->sameReference($pending, $checked)) {
                return false;
            }
            $pending->update(['status' => PaymentTransaction::CANCELLED, 'checked_at' => now()]);
            $currentOrder->events()->create([
                'user_id' => auth()->id(),
                'type' => 'payment',
                'note' => __('order.payment_attempt_released', ['driver' => $pending->driver]),
            ]);

            return true;
        }, 3);

        if (! $released) {
            return $answer;
        }

        return ['paid' => false, 'message' => __('admin.pay_released'), 'type' => 'success'];
    }

    protected function driverOf(Order $order): string
    {
        return (string) app(InstallmentBankReply::class)->latestTransaction($order)?->driver;
    }

    protected function no(string $message): array
    {
        return ['paid' => false, 'message' => $message, 'type' => 'error'];
    }
}
