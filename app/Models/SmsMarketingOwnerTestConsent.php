<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Isolated owner-test proof. This is never a public marketing subscription. */
class SmsMarketingOwnerTestConsent extends Model
{
    protected $table = 'sms_marketing_owner_test_consents';

    protected $fillable = ['actor_id', 'phone', 'phone_hash', 'is_active', 'source', 'source_reference',
        'text_version', 'disclosure', 'locale', 'consented_at', 'withdrawn_at', 'withdrawal_token', 'withdrawal_token_hash'];

    protected $hidden = ['phone', 'phone_hash', 'withdrawal_token', 'withdrawal_token_hash'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'withdrawal_token' => 'encrypted', 'is_active' => 'boolean',
            'consented_at' => 'immutable_datetime', 'withdrawn_at' => 'immutable_datetime'];
    }
}
