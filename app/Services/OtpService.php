<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

class OtpService
{
    private const TTL_SECONDS = 600;

    private const MAX_ATTEMPTS = 5;

    public function issue(int $userId): string
    {
        $code = (string) random_int(100000, 999999);

        Cache::put($this->codeKey($userId), Hash::make($code), self::TTL_SECONDS);
        Cache::forget($this->attemptsKey($userId));

        return $code;
    }

    public function verify(int $userId, string $code): bool
    {
        $hash = Cache::get($this->codeKey($userId));

        if ($hash === null) {
            return false;
        }

        // add + increment is atomic, so parallel guesses cannot slip past the limit.
        Cache::add($this->attemptsKey($userId), 0, self::TTL_SECONDS);
        $attempts = (int) Cache::increment($this->attemptsKey($userId));

        if ($attempts <= self::MAX_ATTEMPTS && Hash::check($code, $hash)) {
            $this->forget($userId);

            return true;
        }

        if ($attempts >= self::MAX_ATTEMPTS) {
            Cache::forget($this->codeKey($userId));
        }

        return false;
    }

    public function forget(int $userId): void
    {
        Cache::forget($this->codeKey($userId));
        Cache::forget($this->attemptsKey($userId));
    }

    private function codeKey(int $userId): string
    {
        return "otp:{$userId}";
    }

    private function attemptsKey(int $userId): string
    {
        return "otp-attempts:{$userId}";
    }
}
