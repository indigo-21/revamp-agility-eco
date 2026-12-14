<?php

namespace App\Http\Controllers;

use App\Http\Requests\VerifyOtpRequest;
use App\Services\OtpService;
use App\Services\VonageSmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SMSSendController extends Controller
{
    public function sendSms(VonageSmsService $vonageSmsService, OtpService $otpService, Request $request)
    {
        $user = $request->user();
        $otp = $otpService->issue($user->id);

        // The code lives hashed in the cache; the column stays empty.
        $user->otp = null;
        $user->save();

        $message = "Hi {$user->firstname}, Your One-Time Password (OTP) is: {$otp} Please enter this code in the app to verify your identity. Thank you,\n";

        try {
            $vonageSmsService->sendSms($user->mobile, $message);
        } catch (\Exception $e) {
            Log::error('OTP SMS failed', ['user_id' => $user->id, 'exception' => $e::class]);

            return response()->json(['status' => 'error', 'message' => 'Failed to send SMS.'], 500);
        }

        return response()->json(['status' => 'success', 'message' => 'SMS sent successfully.']);
    }

    public function verifyOtp(VerifyOtpRequest $request, OtpService $otpService)
    {
        $user = $request->user();
        $code = (string) $request->validated('otp');

        if (! $otpService->verify($user->id, $code)) {
            Log::channel('security')->warning('OTP rejected', ['user_id' => $user->id, 'ip' => $request->ip()]);

            throw ValidationException::withMessages([
                'message' => ['Invalid OTP, please try again.'],
            ]);
        }

        $user->otp_verified_at = now();
        $user->save();

        // Installed apps store this value and only check that it is not null.
        return response()->json([
            'status' => true,
            'otp_verified_at' => true,
            'otp' => (int) $code,
            'message' => 'OTP verified successfully.',
        ]);
    }
}
