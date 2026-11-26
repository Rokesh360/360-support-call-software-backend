<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallDiversionSetting extends Model
{
    protected $table = 'call_diversion_settings';

    protected $fillable = [
        'enabled',
        'destination_number',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }
}
