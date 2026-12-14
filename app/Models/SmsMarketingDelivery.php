<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsMarketingDelivery extends Model
{
    protected $fillable = ['campaign_id', 'consent_id', 'consent_revision', 'phone', 'destination_hash',
        'order_id', 'order_number', 'order_status', 'order_saved_status', 'interest', 'interest_signature', 'personalization_context',
        'message', 'state', 'reason_code', 'reserved_at', 'provider_attempted_at', 'finished_at', 'http_status', 'provider_code'];

    protected $hidden = ['phone', 'destination_hash', 'message'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'message' => 'encrypted', 'consent_revision' => 'integer', 'personalization_context' => 'array',
            'reserved_at' => 'immutable_datetime', 'provider_attempted_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime', 'http_status' => 'integer', 'provider_code' => 'integer'];
    }
}
