<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        // return "Login API is disabled for now";

        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)
            ->where('user_type_id', 4)
            ->with('accountLevel')
            ->first();

        if (!$user) {
            $this->logRefusedLogin($request, null);

            throw ValidationException::withMessages([
                'email' => ['The account you are trying to access does not exist or not a Property Inspector.'],
            ]);
        }

        if ($user->propertyInspector->is_active == 0) {
            $this->logRefusedLogin($request, $user->id);

            throw ValidationException::withMessages([
                'email' => ['Your account is not active. Please contact the administrator.'],
            ]);
        }

        if (!Auth::attempt($request->only('email', 'password'))) {
            // return response()->json([
            //     'message' => 'Invalid credentials'
            // ], 401);
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Login successful',
            'token' => $user->createToken('auth_token')->plainTextToken,
            'user' => $user,
        ]);
    }

    /** A wrong password is logged by the auth Failed event; these never reach it. */
    private function logRefusedLogin(Request $request, ?int $userId): void
    {
        Log::channel('security')->warning('Login refused', ['user_id' => $userId, 'ip' => $request->ip()]);
    }

    public function logout(Request $request, OtpService $otpService)
    {
        // Public on purpose: a phone holding a dead token must still be able to
        // log out. Only the bearer token decides whose session ends.
        $bearer = $request->bearerToken();
        $user = $bearer ? PersonalAccessToken::findToken($bearer)?->tokenable : null;

        if ($user instanceof User) {
            $user->tokens()->delete();

            $user->otp_verified_at = null;
            $user->otp = null;
            $user->save();

            $otpService->forget($user->id);
        }

        return response()->json([
            'status' => true,
            'message' => 'Logout successful',
        ]);
    }
}
