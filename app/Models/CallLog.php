<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallLog extends Model
{
    protected $fillable = [
        'call_id',
        'call_sid',
        'event_key',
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
        'escalated_to_user_id',
        'disposition_at',
        'query_status',
        'started_at',
        'ended_at',
        'answered_at',
        'leg',
    ];

    protected $appends = [
        'display_status',
        'outcome_message',
        'outcome_tone',
        'display_duration',
    ];
    protected $hidden = ['event_key'];

    public function getDisplayStatusAttribute(): ?string
    {
        if ($this->status === 'completed') {
            return $this->recording_url ? 'completed' : 'abandoned';
        }

        return $this->status;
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

    public function getOutcomeToneAttribute(): string
    {
        return match (true) {
            in_array($this->status, ['queued', 'ringing', 'in-progress'], true) => 'ok',
            $this->status === 'completed' && $this->recording_url => 'ok',
            $this->status === 'completed'                        => 'bad',
            default                                              => 'warn',
        };
    }

    public function getDisplayDurationAttribute(): ?int
    {
        if (! $this->recording_url) {
            return null;
        }

        return $this->conversation_duration ?? $this->duration;
    }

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

    public function escalatedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_to_user_id');
    }
}
