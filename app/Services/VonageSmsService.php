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

        $sms = new SMS($to, config('services.vonage.from'), $message);
        $this->vonage->sms()->send($sms);
    }
}
