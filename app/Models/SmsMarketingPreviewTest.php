<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One explicitly authorized test, never a public marketing consent or campaign recipient. */
class SmsMarketingPreviewTest extends Model
{
    public const TABLE = 'sms_marketing_preview_tests';

    protected $table = self::TABLE;

    protected $fillable = ['campaign_id', 'actor_id', 'sample_delivery_id', 'phone', 'destination_hash', 'attestation',
        'attested_at', 'message', 'state', 'withdrawal_token', 'withdrawal_token_hash', 'withdrawn_at',
        'reserved_at', 'provider_attempted_at', 'finished_at', 'http_status', 'provider_code'];

    protected $hidden = ['phone', 'destination_hash', 'message', 'withdrawal_token', 'withdrawal_token_hash'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'message' => 'encrypted', 'withdrawal_token' => 'encrypted',
            'attested_at' => 'immutable_datetime', 'withdrawn_at' => 'immutable_datetime', 'reserved_at' => 'immutable_datetime',
            'provider_attempted_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'http_status' => 'integer', 'provider_code' => 'integer'];
    }
}
