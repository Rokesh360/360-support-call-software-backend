<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateCallDiversionRequest;
use App\Repositories\CallDiversionRepository;

class CallDiversionController extends Controller
{
    public function __construct(private CallDiversionRepository $diversions) {}

    public function show()
    {
        $setting = $this->diversions->current();

        return response()->json([
            'enabled' => $setting?->enabled ?? false,
            'destination_number' => $setting?->destination_number,
        ]);
    }

    public function update(UpdateCallDiversionRequest $request)
    {
        return response()->json($this->diversions->update($request->validated()));
    }
}
