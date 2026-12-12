<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\BankPaymentReview as Review;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderEvent;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Delivery\OrderDeliveryManager;
use App\Services\Orders\OrderResponsibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BankPaymentReview
{
    public const DEFAULT_REJECTION_REASON = 'თანხა არ ჩარიცხულა';
    public const NOT_APPLICABLE = 'not_applicable';

    private const DELIVERY_STATUSES = ['active', 'picked_up', 'delivered', 'held', 'cancelled', 'inactive'];

    public static function groups(): array
    {
        return ['bog' => 'საქართველოს ბანკი', 'tbc' => 'თიბისი', 'credo' => 'კრედო'];
    }

    public function report(
        string $from, string $to, User $actor, ?string $bank = null, ?string $status = null,
        ?string $paymentCode = null, ?string $deliveryStatus = null,
    ): array
    {
        $this->administrator($actor);

        return $this->rows($from, $to, $bank, $status, $paymentCode, $deliveryStatus, app()->getLocale());
    }

    /** Read-only integration for the existing private finance synchronization command. */
    public function rowsForSync(string $from, string $to): array
    {
        return $this->rows($from, $to, null, null, null, null, 'ka');
    }

    private function rows(
        string $from, string $to, ?string $bank, ?string $status, ?string $paymentCode, ?string $deliveryStatus, string $locale,
    ): array
    {
        $bank = in_array($bank, ['all', ''], true) ? null : $bank;
        $status = in_array($status, ['all', ''], true) ? null : $status;
        $paymentCode = in_array($paymentCode, ['all', ''], true) ? null : $paymentCode;
        $deliveryStatus = in_array($deliveryStatus, ['all', ''], true) ? null : $deliveryStatus;
        Validator::make(compact('from', 'to', 'bank', 'status', 'paymentCode', 'deliveryStatus'), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'bank' => ['nullable', Rule::in(array_keys(self::groups()))],
            'status' => ['nullable', Rule::in([Review::PENDING, Review::CONFIRMED, Review::REJECTED, self::NOT_APPLICABLE])],
            'paymentCode' => ['nullable', 'string', 'max:191'],
            'deliveryStatus' => ['nullable', Rule::in(self::DELIVERY_STATUSES)],
        ])->validate();
        if (! Schema::hasTable(Review::TABLE)) {
            return [];
        }

        $deliveries = OrderDelivery::query()
            ->whereDate('delivery_date', '>=', $from)->whereDate('delivery_date', '<=', $to)
            ->whereHas('order', fn (Builder $order) => $order->whereNull('orders.deleted_at'))
            ->with('order.completedBy.user:id,name')
            ->orderBy('delivery_date')->orderBy('id')->get();

        $responsibilities = app(OrderResponsibility::class)->forOrders($deliveries->pluck('order'));
        $candidates = [];
        foreach ($deliveries as $delivery) {
            $order = $delivery->order;
            $payment = self::paymentDetails($delivery, $order);
            $logistics = self::deliveryStatus($delivery, $order);
            if (($bank === null || $bank === $payment['bank'])
                && ($paymentCode === null || $paymentCode === $payment['code'])
                && ($deliveryStatus === null || $deliveryStatus === $logistics)) {
                $candidates[$delivery->getKey()] = [$delivery, $order, $payment, $logistics];
            }
        }
        if ($candidates === []) {
            return [];
        }

        $reviews = Review::query()->whereIntegerInRaw('order_delivery_id', array_keys($candidates))
            ->with('reviewer:id,name')->get()->keyBy('order_delivery_id');
        $methods = PaymentMethod::query()->withTranslation($locale)
            ->whereIn('code', array_unique(array_map(fn (array $row) => $row[2]['code'], $candidates)))
            ->get()->keyBy('code');
        $history = $this->historyNotes(array_map(fn (array $row) => (int) $row[1]->id, $candidates));
        $reviewEvents = OrderEvent::query()
            ->whereIntegerInRaw('order_id', array_map(fn (array $row) => (int) $row[1]->id, $candidates))
            ->where('type', 'delivery_bank_review')->selectRaw('order_id, MAX(id) as review_event_id')
            ->groupBy('order_id')->pluck('review_event_id', 'order_id');
        $result = [];
        foreach ($candidates as $id => [$delivery, $order, $payment, $logistics]) {
            $review = $reviews->get($id);
            $actionable = $payment['identity'] !== null && ! in_array($logistics, ['cancelled', 'inactive'], true);
            $state = $actionable ? self::effectiveStatus($review, $payment['identity']) : self::NOT_APPLICABLE;
            if ($status !== null && $status !== $state) {
                continue;
            }
            $historyNote = $history->get($order->id);
            $hold = $logistics === 'held' ? $delivery->suspension_reason : null;
            $comment = $logistics === 'cancelled' ? ($historyNote ?? $review?->comment)
                : ($state === Review::REJECTED ? $review?->comment : $hold) ?? $historyNote ?? $review?->comment;
            $currentReview = $state === Review::PENDING ? null : $review;
            $result[] = [
                'delivery_id' => (int) $id,
                'order_id' => (int) $order->getKey(),
                'date' => $delivery->delivery_date->toDateString(),
                'bank' => $payment['bank'],
                'bank_label' => $payment['bank_label'],
                'type' => $payment['type'],
                'payment_code' => $payment['code'],
                'payment_label' => self::paymentLabel($payment, $methods->get($payment['code']), $locale),
                'order_number' => (string) $order->number,
                'customer_name' => (string) $delivery->name,
                'operator_name' => $responsibilities[$order->id]['name'] ?? null,
                'amount_cents' => self::cents((string) $order->total),
                'status' => $state,
                'comment' => $comment,
                'reviewed_at' => $currentReview?->reviewed_at?->toDateTimeString(),
                'reviewed_by_name' => $currentReview?->reviewer?->name,
                'review_version' => self::reviewVersion($delivery, $order, $review, (int) ($reviewEvents[$order->id] ?? 0)),
                'delivery_status' => $logistics,
                'held' => $logistics === 'held',
                'can_approve' => $actionable && $state !== Review::CONFIRMED,
                'can_reject' => $actionable && $delivery->status === OrderDelivery::ACTIVE && $state !== Review::REJECTED,
            ];
        }

        return $result;
    }

    private function historyNotes(array $orderIds): Collection
    {
        $newest = OrderEvent::query()->whereIntegerInRaw('order_id', $orderIds)
            ->whereNotNull('note')->where('note', '<>', '')
            ->where(function (Builder $event) {
                $event->whereIn('type', ['delivery_bank_review', 'delivery_suspended', 'delivery_cancelled', 'delivery_comment'])
                    ->orWhere(fn (Builder $status) => $status->where('type', 'status')->where('to', Order::CANCELLED));
            })
            ->selectRaw('MAX(id)')->groupBy('order_id');

        return OrderEvent::query()->whereIn('id', $newest)->pluck('note', 'order_id');
    }

    private static function deliveryStatus(OrderDelivery $delivery, Order $order): string
    {
        return match (true) {
            $delivery->status === OrderDelivery::CANCELLED || $order->status === Order::CANCELLED => 'cancelled',
            $delivery->status === OrderDelivery::DELIVERED => 'delivered',
            $delivery->status !== OrderDelivery::ACTIVE => 'inactive',
            $delivery->isHeld() => 'held',
            $delivery->isPickedUp() => 'picked_up',
            default => 'active',
        };
    }

    private static function paymentDetails(OrderDelivery $delivery, Order $order): array
    {
        $code = trim((string) $order->payment) ?: trim((string) $delivery->payment);
        $normalized = self::normalize($code);
        $identity = self::identity($delivery, $order);
        $type = $identity['payment_type'] ?? match (true) {
            str_starts_with($normalized, 'cash'), str_contains($normalized, 'ნაღდ') => 'cash',
            (bool) preg_match('/transfer|გადარიცხვ/u', $normalized) => 'transfer',
            (bool) preg_match('/split|განაწილ|ნაწილ/u', $normalized) => 'other',
            (bool) preg_match('/install?ment|განვადებ/u', $normalized) => 'installment',
            (bool) preg_match('/card|ბარათ/u', $normalized) => 'card',
            default => 'other',
        };
        $recordedBank = $type === 'transfer'
            ? (trim((string) $order->payment_bank) ?: trim((string) $delivery->payment_bank)) : '';
        $bank = $identity['bank'] ?? self::bank($recordedBank !== '' ? $recordedBank : $normalized);

        return ['code' => $code, 'type' => $type, 'bank' => $bank,
            'bank_label' => self::groups()[$bank] ?? ($recordedBank !== '' ? $recordedBank : null), 'identity' => $identity];
    }

    private static function paymentLabel(array $payment, ?PaymentMethod $method, string $locale): string
    {
        $type = $payment['type'];
        $name = $type === 'cash' ? __('delivery.cash_to_courier', [], $locale)
            : trim((string) $method?->translatedValue('name', $locale));
        if ($name === '') {
            $name = $type === 'other' ? $payment['code'] : __('bank_review.types.'.$type, [], $locale);
        }
        if ($type === 'transfer') {
            $label = $payment['bank_label'] ?? __('delivery.payment_bank_missing', [], $locale);
            if (! str_contains(self::normalize($name), self::normalize($label))
                && ($payment['bank'] === null || self::bank($name) !== $payment['bank'])) {
                $name .= ' — '.$label;
            }
        } elseif (in_array($type, ['card', 'installment'], true) && $payment['bank'] !== null && self::bank($name) !== $payment['bank']) {
            $name .= ' — '.$payment['bank_label'];
        }

        return $name !== '' ? $name : '—';
    }

    public function approve(int $deliveryId, User $actor): Review
    {
        return $this->decide($deliveryId, $this->administrator($actor), Review::CONFIRMED, null);
    }

    public function reject(int $deliveryId, User $actor, ?string $reason = null): Review
    {
        $actor = $this->administrator($actor);
        $reason = trim((string) $reason);
        if ($reason === '') {
            $reason = self::DEFAULT_REJECTION_REASON;
        }
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate();

        return $this->decide($deliveryId, $actor, Review::REJECTED, $reason);
    }

    /** Apply a private workbook decision only to the unchanged reviewed identity. */
    public function decideFromSheet(
        int $id, User $actor, string $decision, string $expectedOrderNumber, string $expectedVersion,
    ): Review {
        $actor = $this->administrator($actor);
        if ($id < 1 || ! in_array($decision, [Review::CONFIRMED, Review::REJECTED], true)
            || $expectedOrderNumber === '' || strlen($expectedOrderNumber) > 191
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $expectedVersion)) {
            throw ValidationException::withMessages(['delivery' => __('bank_review.review_unavailable')]);
        }

        return $this->decide($id, $actor, $decision,
            $decision === Review::REJECTED ? self::DEFAULT_REJECTION_REASON : null,
            ['order_number' => $expectedOrderNumber, 'version' => $expectedVersion]);
    }

    /** Pass the monotonic review-event ID from the same database snapshot as the models. */
    public static function reviewVersion(OrderDelivery $delivery, Order $order, ?Review $review, int $lastReviewEventId = 0): ?string
    {
        $identity = self::identity($delivery, $order);
        if ($identity === null || $order->trashed() || $order->status === Order::CANCELLED
            || ! in_array($delivery->status, [OrderDelivery::ACTIVE, OrderDelivery::DELIVERED], true)
            || (int) $delivery->order_id !== (int) $order->getKey()) {
            return null;
        }

        return hash('sha256', json_encode([
            'format' => 1,
            'order_id' => (int) $order->getKey(),
            'delivery_id' => (int) $delivery->getKey(),
            'order_number' => (string) $order->number,
            'identity' => $identity,
            'status' => self::effectiveStatus($review, $identity),
            'review' => $review?->exists ? [
                'id' => (int) $review->getKey(),
                'status' => $review->status,
                'bank' => $review->bank,
                'payment_type' => $review->payment_type,
                'payment_code' => $review->payment_code,
                'amount_cents' => $review->amount_cents,
                'reviewed_by' => $review->reviewed_by,
                'reviewed_at' => $review->reviewed_at?->format('Y-m-d H:i:s.u'),
                'updated_at' => $review->updated_at?->format('Y-m-d H:i:s.u'),
                'suspension_event_id' => $review->suspension_event_id,
            ] : null,
            'review_event_id' => $lastReviewEventId,
        ], JSON_THROW_ON_ERROR));
    }

    public static function groupFor(OrderDelivery $delivery, ?Order $order = null): ?string
    {
        return self::identity($delivery, $order ?? $delivery->order)['bank'] ?? null;
    }

    public static function statusFor(OrderDelivery $delivery, ?Order $order = null): ?string
    {
        $identity = self::identity($delivery, $order ?? $delivery->order);
        if ($identity === null || ! Schema::hasTable(Review::TABLE)) {
            return null;
        }

        return self::effectiveStatus(self::review($delivery), $identity);
    }

    /** Call with the order and delivery already locked by the delivery manager. */
    public static function assertHandoverAllowed(OrderDelivery $delivery, ?Order $order = null): void
    {
        $status = self::statusFor($delivery, $order);
        if ($status !== null && $status !== Review::CONFIRMED) {
            $key = $status === Review::REJECTED ? 'handover_rejected' : 'handover_pending';
            throw ValidationException::withMessages(['delivery' => __('bank_review.'.$key)]);
        }
    }

    /** A staff resume cannot clear a current bank hold before a new bank confirmation. */
    public static function assertResumeAllowed(OrderDelivery $delivery, ?Order $order = null): void
    {
        $order ??= $delivery->order;
        if (! $delivery->isManuallySuspended() || self::identity($delivery, $order) === null || ! Schema::hasTable(Review::TABLE)) {
            return;
        }
        $review = self::review($delivery);
        if ($review?->status === Review::REJECTED && self::ownsSuspension($delivery, $order, $review)) {
            throw ValidationException::withMessages(['delivery' => __('bank_review.handover_rejected')]);
        }
    }

    private function decide(int $id, User $actor, string $decision, ?string $reason, ?array $expectedSheet = null): Review
    {
        if (! Schema::hasTable(Review::TABLE)) {
            throw ValidationException::withMessages(['delivery' => __('bank_review.review_unavailable')]);
        }
        return DB::transaction(function () use ($id, $actor, $decision, $reason, $expectedSheet): Review {
            // Keep the same lock order as OrderDeliveryManager::lockPair().
            $reference = OrderDelivery::query()->findOrFail($id, ['id', 'order_id']);
            $order = Order::withTrashed()->whereKey($reference->order_id)->lockForUpdate()->firstOrFail();
            $delivery = OrderDelivery::query()->whereKey($id)->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $identity = self::identity($delivery, $order);
            if ($identity === null || $order->trashed() || $order->status === Order::CANCELLED
                || ! in_array($delivery->status, [OrderDelivery::ACTIVE, OrderDelivery::DELIVERED], true)
                || ($decision === Review::REJECTED && $delivery->status !== OrderDelivery::ACTIVE)) {
                throw ValidationException::withMessages(['delivery' => __('bank_review.review_unavailable')]);
            }

            $review = Review::query()->where('order_delivery_id', $id)->lockForUpdate()->first() ?? new Review;
            if ($expectedSheet !== null) {
                $lastReviewEventId = (int) $order->events()->where('type', 'delivery_bank_review')->max('id');
                $version = self::reviewVersion($delivery, $order, $review, $lastReviewEventId);
                if ($version === null || (string) $order->number !== $expectedSheet['order_number']
                    || ! hash_equals($version, $expectedSheet['version'])) {
                    throw ValidationException::withMessages(['delivery' => __('bank_review.review_unavailable')]);
                }
            }
            $previous = self::effectiveStatus($review, $identity);
            if ($previous === $decision && ($decision === Review::CONFIRMED || $delivery->isManuallySuspended())) {
                return $review;
            }

            $owned = self::ownsSuspension($delivery, $order, $review);
            $suspensionEvent = $owned ? $review->suspension_event_id : null;
            if ($decision === Review::REJECTED && ! $delivery->isManuallySuspended()) {
                app(OrderDeliveryManager::class)->suspend($id, $reason ?? self::DEFAULT_REJECTION_REASON, $actor);
                $suspensionEvent = self::lastSuspensionEvent($order);
                if ($suspensionEvent === null) {
                    throw new \RuntimeException('The delivery suspension event was not recorded.');
                }
            }

            $review->forceFill($identity + [
                'order_delivery_id' => $id,
                'status' => $decision,
                'comment' => $reason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'suspension_event_id' => $decision === Review::REJECTED ? $suspensionEvent : null,
            ])->save();

            if ($decision === Review::CONFIRMED && $owned) {
                app(OrderDeliveryManager::class)->resume($id, $actor);
            }
            $order->events()->create([
                'user_id' => $actor->id,
                'type' => 'delivery_bank_review',
                'from' => $previous,
                'to' => $decision,
                'note' => $reason,
            ]);

            return $review;
        }, 3);
    }

    private static function review(OrderDelivery $delivery): ?Review
    {
        return Review::query()->where('order_delivery_id', $delivery->getKey())->first();
    }

    private static function effectiveStatus(?Review $review, array $identity): string
    {
        return $review !== null
            && in_array($review->status, [Review::CONFIRMED, Review::REJECTED], true)
            && $review->bank === $identity['bank']
            && $review->payment_type === $identity['payment_type']
            && $review->payment_code === $identity['payment_code']
            && $review->amount_cents === $identity['amount_cents']
            ? $review->status : Review::PENDING;
    }

    private static function ownsSuspension(OrderDelivery $delivery, Order $order, Review $review): bool
    {
        return $delivery->isManuallySuspended() && $review->suspension_event_id !== null
            && self::lastSuspensionEvent($order) === $review->suspension_event_id;
    }

    private static function lastSuspensionEvent(Order $order): ?int
    {
        $event = $order->events()->whereIn('type', ['delivery_suspended', 'delivery_resumed'])->latest('id')->first(['id', 'type']);

        return $event?->type === 'delivery_suspended' ? (int) $event->id : null;
    }

    private static function identity(OrderDelivery $delivery, ?Order $order): ?array
    {
        if ($order === null) {
            return null;
        }
        $payment = self::normalize((string) $order->payment);
        if (preg_match('/split|განაწილ|ნაწილ/u', $payment)) {
            return null;
        }
        if (preg_match('/transfer|გადარიცხვ/u', $payment)) {
            $recordedBank = trim((string) $order->payment_bank);
            $bank = $recordedBank === ''
                ? (self::bank($payment) ?? self::bank((string) $delivery->payment_bank))
                : self::bank($recordedBank);
            $type = 'transfer';
            if (! in_array($bank, ['bog', 'tbc'], true)) {
                return null;
            }
        } elseif (preg_match('/install?ment|განვადებ/u', $payment)) {
            $bank = self::bank($payment);
            $type = 'installment';
            if ($bank === null) {
                return null;
            }
        } else {
            return null;
        }

        return ['bank' => $bank, 'payment_type' => $type, 'payment_code' => $payment,
            'amount_cents' => self::cents((string) $order->total)];
    }

    private static function cents(string $total): int
    {
        [$whole, $fraction] = array_pad(explode('.', ltrim($total, '-'), 2), 2, '0');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return str_starts_with($total, '-') ? -$cents : $cents;
    }

    private static function normalize(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value, 'UTF-8')) ?? '';
    }

    private static function bank(string $value): ?string
    {
        $label = self::normalize($value);

        return match (true) {
            str_starts_with($label, 'bog'), str_contains($label, 'bankofgeorgia'), str_contains($label, 'საქართველოსბანკ'),
            str_contains($label, 'საქბანკ'), str_contains($label, 'sakartvelosbank') => 'bog',
            str_starts_with($label, 'tbc'), str_contains($label, 'tbcbank'), str_contains($label, 'თიბისი'), str_starts_with($label, 'თბს') => 'tbc',
            str_starts_with($label, 'credo'), str_contains($label, 'კრედო') => 'credo',
            default => match ($label) {'transferbog' => 'bog', 'transfertbc' => 'tbc', default => null},
        };
    }

    private function administrator(User $actor): User
    {
        $current = User::query()->find($actor->getKey());
        if (! $current?->isAdmin()) {
            throw new AuthorizationException;
        }

        return $current;
    }
}
