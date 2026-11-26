<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\StoreEmployeeRequest;
use App\Models\User;
use App\Repositories\AdminAuthRepository;
use App\Services\ExotelService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EmployeeController extends Controller
{
    public function __construct(
        private AdminAuthRepository $auth,
        private ExotelService $exotel
    ) {}

    public function index()
    {
        return response()->json([
            'data' => User::query()
                ->where('is_admin', false)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'phone', 'exotel_synced_at', 'created_at']),
        ]);
    }

    public function store(StoreEmployeeRequest $request)
    {
        $employee = User::create($request->validated());

        try {
            $this->syncWithExotel($employee);
        } catch (RuntimeException $exception) {
            Log::error('Could not create employee as an Exotel co-worker', [
                'employee_id' => $employee->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'The employee was saved locally, but Exotel co-worker creation failed.',
                'employee_id' => $employee->id,
                'exotel_sync_required' => true,
                'exotel_error' => $exception->getMessage(),
            ], 502);
        }

        return response()->json([
            'employee' => $employee->only(['id', 'name', 'email', 'phone', 'exotel_synced_at']),
            'exotel_role' => 'user',
        ], 201);
    }

    public function syncExotel(User $employee)
    {
        abort_if($employee->is_admin, 404);

        if ($employee->exotel_synced_at) {
            return response()->json([
                'employee_id' => $employee->id,
                'exotel_synced' => true,
                'message' => 'Employee is already synced with Exotel.',
            ]);
        }

        try {
            $this->syncWithExotel($employee);
        } catch (RuntimeException $exception) {
            Log::error('Could not sync employee as an Exotel co-worker', [
                'employee_id' => $employee->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'Exotel co-worker creation failed. The employee remains local and can be retried.',
                'exotel_error' => $exception->getMessage(),
            ], 502);
        }

        return response()->json([
            'employee_id' => $employee->id,
            'exotel_synced' => true,
            'exotel_role' => 'user',
        ]);
    }

    public function login(LoginRequest $request)
    {
        $credentials = $request->validated();
        $employee = $this->auth->findEmployeeByEmail($credentials['email']);

        if (! $employee || ! Hash::check($credentials['password'], $employee->password)) {
            return response()->json(['message' => 'The provided credentials are invalid.'], 401);
        }

        $issuedToken = $this->auth->issueToken($employee);

        return response()->json([
            'token' => $issuedToken['plain_text_token'],
            'token_type' => 'Bearer',
            'expires_at' => $issuedToken['token']->expires_at,
            'user' => $employee->only(['id', 'name', 'email', 'phone']),
        ]);
    }

    // private function syncWithExotel(User $employee): void
    // {
    //     $this->exotel->createCoworker($employee);
    //     $employee->forceFill(['exotel_synced_at' => now()])->save();
    // }

    private function syncWithExotel(User $employee): void
    {
        $this->exotel->createCoworker($employee);

        if (config('exotel.sync_coworkers')) {
            $employee->forceFill(['exotel_synced_at' => now()])->save();
        }
    }
}
