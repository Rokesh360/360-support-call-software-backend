<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Call extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'from_number', 'to_number', 'exotel_sid'];
    protected $appends = ['customer_number', 'agent_number'];

    protected static function booted(): void
    {
        static::saving(function (Call $call) {
            $call->from_normalized = Contact::normalizePhone($call->from_number) ?: null;
            $call->to_normalized   = Contact::normalizePhone($call->to_number) ?: null;
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
    public function logs(): HasMany
    {
        return $this->hasMany(CallLog::class);
    }
    public function latestLog(): HasOne
    {
        return $this->hasOne(CallLog::class)
            ->ofMany(
                ['id' => 'max'],
                fn($query) => $query->where('leg', 'primary')
            );
    }

    public function getCustomerNumberAttribute(): ?string
    {
        return $this->latestLog?->direction === 'outbound' ? $this->to_number : $this->from_number;
    }

    public function getAgentNumberAttribute(): ?string
    {
        return $this->latestLog?->direction === 'outbound' ? $this->from_number : $this->to_number;
    }
}
