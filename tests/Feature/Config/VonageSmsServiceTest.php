<?php

namespace Tests\Feature\Config;

use App\Services\VonageSmsService;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class VonageSmsServiceTest extends TestCase
{
    public function test_without_vonage_credentials_no_sms_is_sent_and_nothing_throws(): void
    {
        config(['services.vonage.key' => '', 'services.vonage.secret' => '']);
        Log::spy();

        (new VonageSmsService())->sendSms('447700900123', 'Test message');

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message) => str_contains($message, 'SMS not sent'))
            ->once();
    }
}
