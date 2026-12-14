<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsMarketingTestSend extends Model
{
    protected $table = 'sms_marketing_test_sends';

    protected $fillable = ['destination_hash', 'actor_id', 'consent_kind', 'consent_id', 'consent_revision',
        'state', 'reserved_at', 'finished_at', 'http_status', 'provider_code'];

    protected $hidden = ['destination_hash'];

    protected function casts(): array
    {
        return ['reserved_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'consent_revision' => 'integer', 'http_status' => 'integer', 'provider_code' => 'integer'];
    }
}
