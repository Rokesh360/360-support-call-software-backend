<?php

namespace App\Repositories;

use App\Models\CallDiversionSetting;

class CallDiversionRepository
{
    public function current(): ?CallDiversionSetting
    {
        return CallDiversionSetting::query()->find(1);
    }

    public function update(array $data): CallDiversionSetting
    {
        $setting = $this->current();
        if (! $setting) {
            $setting = new CallDiversionSetting;
            $setting->id = 1;
        }

        $setting->fill([
            'enabled' => $data['enabled'],
            'destination_number' => $data['destination_number'] ?? null,
        ]);
        $setting->save();

        return $setting->refresh();
    }
}
