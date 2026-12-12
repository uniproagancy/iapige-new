<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesChatLeadEvent extends Model
{
    public const TABLE = 'sales_chat_lead_events';

    protected $table = self::TABLE;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'cycle' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(CallbackRequest::class, 'callback_request_id');
    }
}
