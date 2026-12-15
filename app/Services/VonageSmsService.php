<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Vonage\Client;
use Vonage\Client\Credentials\Basic;
use Vonage\SMS\Message\SMS;

class VonageSmsService
{
    protected Client $vonage;

    public function __construct()
    {
        $credentials = new Basic(
            config('services.vonage.key'),
            config('services.vonage.secret')
        );

        $this->vonage = new Client($credentials);
    }

    public function sendSms(string $to, string $message): void
    {
        // Environments without Vonage credentials (staging) must never try to send.
        if (blank(config('services.vonage.key')) || blank(config('services.vonage.secret'))) {
            Log::info('SMS not sent: Vonage is not configured', ['to_ending' => substr($to, -3)]);

            return;
        }

        if (! $this->isAllowedRecipient($to)) {
            Log::info('SMS not sent: recipient is not on the allow-list', ['to_ending' => substr($to, -3)]);

            return;
        }

        $sms = new SMS($to, config('services.vonage.from'), $message);
        $this->vonage->sms()->send($sms);
    }

    /**
     * With no allow-list (production) every number is allowed. With one (staging),
     * numbers match on their last 9 digits, so +44 7700 900111, 07700900111 and 447700900111 are the same.
     */
    public function isAllowedRecipient(string $to): bool
    {
        $allowed = array_filter(array_map(
            fn ($n) => $this->lastDigits($n),
            explode(',', (string) config('services.vonage.allowed_recipients'))
        ));

        if ($allowed === []) {
            return true;
        }

        return in_array($this->lastDigits($to), $allowed, true);
    }

    private function lastDigits(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        return $digits === '' ? '' : substr($digits, -9);
    }
}
