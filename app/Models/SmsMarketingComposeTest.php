<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A single authorized compose test, isolated from customer campaigns and public consent. */
class SmsMarketingComposeTest extends Model
{
    public const TABLE = 'sms_marketing_compose_tests';

    protected $table = self::TABLE;

    protected $fillable = ['actor_id', 'request_hash', 'session_hash', 'payload_hash', 'phone', 'destination_hash',
        'message', 'product_context', 'attestation', 'attested_at', 'state', 'withdrawal_token', 'withdrawal_token_hash',
        'withdrawn_at', 'reserved_at', 'provider_attempted_at', 'finished_at', 'http_status', 'provider_code'];

    protected $hidden = ['phone', 'destination_hash', 'message', 'withdrawal_token', 'withdrawal_token_hash',
        'request_hash', 'session_hash', 'payload_hash'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'message' => 'encrypted', 'withdrawal_token' => 'encrypted', 'product_context' => 'array',
            'attested_at' => 'immutable_datetime', 'withdrawn_at' => 'immutable_datetime', 'reserved_at' => 'immutable_datetime',
            'provider_attempted_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'http_status' => 'integer', 'provider_code' => 'integer'];
    }
}
