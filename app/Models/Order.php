<?php

namespace App\Models;

use App\Mail\OrderCompletedNotice;
use App\Services\OrderFollowup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Order extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'number', 'user_id', 'cart_id', 'status',
        'name', 'phone', 'email',
        'delivery', 'delivery_city_id', 'city', 'address', 'is_regional', 'comment',
        'payment', 'payment_bank', 'payment_status', 'is_paid', 'paid_at', 'installment_months',
        'subtotal', 'shipping', 'total',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'shipping' => 'decimal:2',
            'total' => 'decimal:2',
            'is_paid' => 'boolean',
            'is_regional' => 'boolean',
            'paid_at' => 'datetime',
            'cash_approved_at' => 'datetime',
            'cash_approved_total' => 'decimal:2',
            'installment_months' => 'integer',
        ];
    }

    public const NEW = 'new';

    public const VIEWED = 'viewed';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const NOANSWER = 'noanswer';

    public const CALLLATER = 'calllater';

    public const SELECTING = 'selecting';

    public const LINK_SENT = 'link_sent';

    public const INSTALLMENT_SUBMITTED = 'installment_submitted';

    public const AWAITING_TRANSFER = 'awaiting_transfer';

    public const LEAD_OUTCOMES = [
        self::NOANSWER, self::CALLLATER, self::SELECTING, self::LINK_SENT, self::INSTALLMENT_SUBMITTED, self::AWAITING_TRANSFER,
        self::COMPLETED, self::CANCELLED,
    ];

    public const LEAD_STATUSES = [
        self::NEW, self::VIEWED, self::NOANSWER, self::CALLLATER, self::SELECTING, self::LINK_SENT,
        self::INSTALLMENT_SUBMITTED, self::AWAITING_TRANSFER,
    ];

    public const STATUSES = [...self::LEAD_STATUSES, self::COMPLETED, self::CANCELLED];

    /* Still on somebody's desk. */
    public const OPEN = [self::NEW, self::VIEWED, self::LINK_SENT];

    /* Done with, one way or the other. */
    public const ARCHIVED = [self::COMPLETED, self::CANCELLED];

    public static function labels(): array
    {
        return [
            self::NEW => __('order.status.new'),
            self::VIEWED => __('order_lead.result_required'),
            self::COMPLETED => __('order.status.completed'),
            self::CANCELLED => __('order.status.cancelled'),
            self::NOANSWER => __('order.status.noanswer'),
            self::CALLLATER => __('order.status.calllater'),
            self::SELECTING => __('order_lead.selecting'),
            self::LINK_SENT => __('order_lead.link_sent'),
            self::INSTALLMENT_SUBMITTED => __('order_lead.installment_submitted'),
            self::AWAITING_TRANSFER => __('order_lead.awaiting_transfer'),
        ];
    }

    public function isArchived(): bool
    {
        return in_array($this->status, self::ARCHIVED, true);
    }

    public function deliveryCity(): BelongsTo
    {
        return $this->belongsTo(DeliveryCity::class, 'delivery_city_id');
    }

    /*
     | The original operator to open or move on the order, including orders
     | whose first pickup occurred under the older status-changing workflow.
     */
    public function pickedUp(): HasOne
    {
        return $this->hasOne(OrderEvent::class)->ofMany(
            ['id' => 'min'],
            fn ($q) => $q->whereNotNull('user_id')->where('from', self::NEW)
                ->where(fn ($pickup) => $pickup->where('type', 'status')
                    ->orWhere(fn ($opened) => $opened->where('type', OrderFollowup::OPENED)->where('to', self::NEW)
                        ->whereNotIn('user_id', User::withRole(User::ADMIN)->select('id')))),
        );
    }

    /* The queue starts a new reading cycle after each follow-up, but the
       original pickedUp event remains unchanged for historical reporting. */
    public function latestQueueAction(): HasOne
    {
        return $this->hasOne(OrderEvent::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->where(fn ($queue) => $queue
                ->where(fn ($opened) => $opened
                    ->where('type', OrderFollowup::OPENED)->whereNotNull('user_id')
                    ->whereNotIn('user_id', User::withRole(User::ADMIN)->select('id')))
                ->orWhere(fn ($status) => $status
                    ->where('type', 'status')
                    ->where(fn ($transition) => $transition->where('to', self::NEW)
                        ->orWhere(fn ($pickup) => $pickup
                            ->where('from', self::NEW)->whereNotNull('user_id'))))),
        );
    }

    public function queuePickup(): ?OrderEvent
    {
        $event = $this->latestQueueAction;
        if ($this->status === self::NEW) {
            return $event?->type === OrderFollowup::OPENED && $event->to === self::NEW ? $event : null;
        }

        return $event?->user_id !== null ? $event : null;
    }

    /** Read-only working state: a current operator has opened this NEW cycle. */
    public function currentNewOpening(): HasOne
    {
        return $this->hasOne(OrderEvent::class)->ofMany(['id' => 'min'], function ($opened): void {
            $opened->where('order_events.type', OrderFollowup::OPENED)
                ->where('order_events.to', self::NEW)
                ->whereIn('order_events.user_id', User::withRole(User::OPERATOR)->select('id'))
                ->whereHas('order', fn ($order) => $order->where('orders.status', self::NEW))
                ->whereNotExists(function ($later): void {
                    $later->selectRaw('1')->from('order_events as later_queue_cycle')
                        ->whereColumn('later_queue_cycle.order_id', 'order_events.order_id')
                        ->whereColumn('later_queue_cycle.id', '>', 'order_events.id')
                        ->whereIn('later_queue_cycle.type', OrderFollowup::CYCLE_EVENTS);
                });
        });
    }

    /** Do not overwrite the persisted status or its scheduling/history semantics. */
    public function queueStatus(): string
    {
        return $this->status === self::NEW && $this->currentNewOpening !== null
            ? self::VIEWED : $this->status;
    }

    public function currentFollowupOpening(): HasOne
    {
        return $this->hasOne(OrderEvent::class)->ofMany(['id' => 'min'], function ($opened): void {
            $opened->where('order_events.type', OrderFollowup::OPENED)
                ->whereNotIn('order_events.user_id', User::withRole(User::ADMIN)->select('id'))
                ->whereIn('order_events.to', [self::NOANSWER, self::CALLLATER])
                ->whereHas('order', fn ($order) => $order->whereColumn('orders.status', 'order_events.to'))
                ->whereNotExists(function ($later): void {
                    $later->selectRaw('1')->from('order_events as later_outcome')
                        ->whereColumn('later_outcome.order_id', 'order_events.order_id')
                        ->whereColumn('later_outcome.id', '>', 'order_events.id')
                        ->whereIn('later_outcome.type', OrderFollowup::CYCLE_EVENTS);
                });
        });
    }

    public function followupReminder(): HasOne
    {
        return $this->hasOne(OrderEvent::class)
            ->ofMany(['id' => 'max'], fn ($events) => $events->where('type', 'status'))
            ->whereNull('order_events.user_id')
            ->where('order_events.to', self::NEW)
            ->whereIn('order_events.from', [self::NOANSWER, self::CALLLATER])
            ->whereHas('order', fn ($order) => $order->where('orders.status', self::NEW));
    }

    public function followupSchedule(): HasOne
    {
        return $this->hasOne(OrderEvent::class)
            ->ofMany(['id' => 'max'], fn ($events) => $events->whereIn('type', OrderFollowup::CYCLE_EVENTS))
            ->where('order_events.type', OrderFollowup::WAITING)
            ->whereNotNull('order_events.due_at')
            ->whereIn('order_events.to', [self::NOANSWER, self::CALLLATER])
            ->whereHas('order', fn ($order) => $order
                ->where('orders.is_paid', false)
                ->whereColumn('orders.status', 'order_events.to'));
    }

    public function completedBy(): HasOne
    {
        // A later completion without an actor stays unassigned instead of borrowing an earlier operator.
        return $this->hasOne(OrderEvent::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->where('type', 'status')->where('to', self::COMPLETED),
        );
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /* The owner who said yes to a large cash-on-delivery order. */
    public function cashApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cash_approved_by');
    }

    protected static function booted(): void
    {
        /* The number is the row's own id, so deleting an order can never hand
           its number to the next one. The id is only known once the row is
           written, so it goes in with a placeholder and is stamped after. */
        static::creating(function (self $order) {
            if (! $order->number) {
                $order->number = static::placeholder();
            }
        });

        static::created(function (self $order) {
            if (str_starts_with((string) $order->number, self::TEMPORARY)) {
                $order->forceFill(['number' => $order->buildNumber()])->saveQuietly();
            }
        });

        /* Here rather than in the admin's status buttons, so every way an
           order becomes completed sends the same mail. */
        static::updated(function (self $order) {
            if ($order->wasChanged('status') && $order->status === self::COMPLETED) {
                OrderCompletedNotice::dispatchFor($order);
            }
        });
    }

    public const TEMPORARY = 'TMP-';

    public static function placeholder(): string
    {
        return self::TEMPORARY.Str::upper(Str::random(12));
    }

    public function buildNumber(): string
    {
        return sprintf('IAPI-%s-%05d', ($this->created_at ?? now())->format('ymd'), $this->getKey());
    }

    /* Kept so the places that ask for a number still work; the real one is
       stamped on by the model once the row exists. */
    public static function nextNumber(): string
    {
        return static::placeholder();
    }
}
