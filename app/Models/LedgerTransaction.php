<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerTransaction extends Model
{
    protected $fillable = [
        'organization_id', 'agent_id', 'type', 'cost', 'revenue',
        'profit', 'duration_seconds', 'reference',
    ];

    protected function casts(): array
    {
        return ['cost' => 'decimal:4', 'revenue' => 'decimal:4', 'profit' => 'decimal:4'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
