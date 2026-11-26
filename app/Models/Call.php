<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Call extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'raw_payload' => 'array',
        'started_at'  => 'datetime',
        'ended_at'    => 'datetime',
    ];

    protected $appends = ['display_status', 'outcome_message'];

    public function getDisplayStatusAttribute(): string
    {
        if ($this->status === 'completed') {
            return $this->recording_url ? 'completed' : 'abandoned';
        }

        return (string) $this->status;
    }

    public function getOutcomeMessageAttribute(): string
    {
        return match (true) {
            in_array($this->status, ['queued', 'ringing'], true) => 'Call is connecting',
            $this->status === 'in-progress'                      => 'Call in progress',
            $this->status === 'completed' && $this->recording_url => 'Call was successful',
            $this->status === 'completed'                        => 'Client hung-up during call',
            $this->status === 'busy'                             => 'Number was busy',
            $this->status === 'canceled'                         => 'Call was canceled',
            in_array($this->status, ['no-answer', 'failed'], true) => 'Client hung-up before connecting to agent',
            default                                              => 'Unknown',
        };
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}
