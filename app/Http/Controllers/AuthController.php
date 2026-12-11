<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Repositories\AdminAuthRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(private AdminAuthRepository $auth) {}

    public function login(LoginRequest $request)
    {
        $credentials = $request->validated();
        $user = $this->auth->findAdminByEmail($credentials['email']);

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'The provided credentials are invalid.'], 401);
        }

        $issuedToken = $this->auth->issueToken($user);

        return response()->json([
            'token' => $issuedToken['plain_text_token'],
            'token_type' => 'Bearer',
            'expires_at' => $issuedToken['token']->expires_at,
            'user' => $user->only(['id', 'name', 'email', 'phone']),
            'exotel_caller_id' => config('exotel.caller_id'),
        ]);
    }

    public function logout(Request $request)
    {
        $this->auth->revokeToken($request->attributes->get('admin_api_token'));

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request)
    {
        return response()->json([
            ...$request->user()->only(['id', 'name', 'email', 'phone']),
            'exotel_caller_id' => config('exotel.caller_id'),
        ]);
    }
}
