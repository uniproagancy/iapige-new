<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmsMarketingCampaign extends Model
{
    protected $fillable = ['actor_id', 'state', 'body', 'statuses', 'audience_filters', 'confirmation_token_hash',
        'preview_expires_at', 'confirmed_at', 'completed_at'];

    protected $hidden = ['confirmation_token_hash'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'statuses' => 'array', 'audience_filters' => 'array', 'preview_expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(SmsMarketingDelivery::class, 'campaign_id');
    }
}
