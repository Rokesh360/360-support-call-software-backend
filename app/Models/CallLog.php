<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallLog extends Model
{
    protected $fillable = [
        'call_id',
        'call_sid',
        'event_type',
        'old_status',
        'new_status',
        'description',
        'source',
        'payload',
        'direction',
        'status',
        'duration',
        'conversation_duration',
        'disconnected_by',
        'recording_url',
        'disposition',
        'disposition_reason',
        'disposition_at',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'disposition_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(Call::class, 'call_id');
    }
}
