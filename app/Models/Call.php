<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Call extends Model
{
    protected $fillable = [
        'agent_id',
        'agent_number',
        'customer_number',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(CallLog::class, 'call_id');
    }

    public function latestLog(): HasOne
    {
        return $this->hasOne(CallLog::class, 'call_id')->latestOfMany();
    }
}