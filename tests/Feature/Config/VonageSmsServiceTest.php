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

    public function test_with_an_allow_list_a_number_outside_it_is_not_sent_to(): void
    {
        config([
            'services.vonage.key' => 'fake-key',
            'services.vonage.secret' => 'fake-secret',
            'services.vonage.allowed_recipients' => '+44 7700 900111, 07700900222',
        ]);
        Log::spy();

        (new VonageSmsService())->sendSms('447700900123', 'Test message');

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message) => str_contains($message, 'SMS not sent'))
            ->once();
    }

    public function test_allow_list_matches_numbers_written_in_different_formats(): void
    {
        config(['services.vonage.allowed_recipients' => '+44 7700 900111, 07700900222']);

        $service = new VonageSmsService();

        $this->assertTrue($service->isAllowedRecipient('447700900111'));
        $this->assertTrue($service->isAllowedRecipient('+447700900222'));
        $this->assertTrue($service->isAllowedRecipient('07700900111'));
        $this->assertFalse($service->isAllowedRecipient('447700900123'));
    }

    public function test_without_an_allow_list_every_number_is_allowed(): void
    {
        config(['services.vonage.allowed_recipients' => '']);

        $this->assertTrue((new VonageSmsService())->isAllowedRecipient('447700900123'));
    }
}
