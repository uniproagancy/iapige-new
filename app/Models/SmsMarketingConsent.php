<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmsMarketingConsent extends Model
{
    public const TABLE = 'sms_marketing_consents';

    protected $table = self::TABLE;

    protected $fillable = [
        'phone', 'is_subscribed', 'consented_at', 'withdrawn_at', 'text_version',
        'disclosure', 'locale', 'source', 'source_reference', 'user_id', 'revision',
        'withdrawal_token', 'withdrawal_token_hash',
    ];

    protected $hidden = ['withdrawal_token', 'withdrawal_token_hash'];

    protected function casts(): array
    {
        return ['is_subscribed' => 'boolean', 'consented_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime', 'revision' => 'integer', 'withdrawal_token' => 'encrypted'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(SmsMarketingConsentEvent::class, 'sms_marketing_consent_id');
    }
}
