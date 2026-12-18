<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * Driver app login. Tokens are issued to drivers only; admins and other
     * roles use the web app (session login), so a leaked admin password can't
     * mint a long-lived API token.
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json([
                'message' => 'Invalid login details',
            ], 401);
        }

        if (! $user->isDriver()) {
            return response()->json([
                'code' => 'drivers_only',
                'message' => 'This app is for drivers only. Please use the TSP web app.',
            ], 403);
        }

        $token = $user->createToken('driver-mobile-app')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->append('is_contractor'),
        ]);
    }
}
