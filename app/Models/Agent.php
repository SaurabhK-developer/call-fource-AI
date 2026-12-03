<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Agent extends Model
{
    protected $fillable = [
        'organization_id', 'name', 'phone_number', 'voice', 'languages',
        'direction', 'call_type', 'status', 'transfer_enabled', 'transfer_number',
    ];

    protected function casts(): array
    {
        return ['languages' => 'array', 'transfer_enabled' => 'boolean'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
