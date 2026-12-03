<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Purchase extends Model
{
    protected $fillable = [
        'organization_id', 'package_id', 'checkout_session_id',
        'payment_intent_id', 'status', 'amount', 'credits',
    ];
}
