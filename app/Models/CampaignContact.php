<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CampaignContact extends Model
{
    protected $fillable = [
        'campaign_id', 'phone_number', 'name', 'context', 'custom_data',
        'status', 'attempts', 'duration_seconds',
    ];

    protected function casts(): array
    {
        return ['custom_data' => 'array'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }
}
