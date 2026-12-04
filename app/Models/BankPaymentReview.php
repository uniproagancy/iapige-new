<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BankPaymentReview extends Model
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const TABLE = 'order_delivery_bank_reviews';

    protected $table = self::TABLE;

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'reviewed_at' => 'datetime', 'suspension_event_id' => 'integer'];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
