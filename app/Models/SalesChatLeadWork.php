<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesChatLeadWork extends Model
{
    public const TABLE = 'sales_chat_lead_work_states';

    protected $table = self::TABLE;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['followup_at' => 'immutable_datetime', 'queue_at' => 'immutable_datetime', 'outcome_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime', 'cycle' => 'integer', 'version' => 'integer'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(CallbackRequest::class, 'callback_request_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SalesChatLeadEvent::class, 'work_state_id');
    }
}
