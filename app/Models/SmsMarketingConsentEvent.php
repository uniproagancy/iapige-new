<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsMarketingConsentEvent extends Model
{
    public const TABLE = 'sms_marketing_consent_events';

    protected $table = self::TABLE;

    public const UPDATED_AT = null;

    protected $fillable = [
        'sms_marketing_consent_id', 'action', 'revision', 'source', 'source_reference',
        'user_id', 'text_version', 'disclosure', 'locale', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
