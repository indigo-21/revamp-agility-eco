<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\VonageSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class OtpTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    /** @var array<int, array{to: string, code: string}> */
    private array $texts = [];

    public function test_send_and_verify_need_a_token(): void
    {
        $this->fakeSms();

        $this->postJson('/api/send-sms', ['id' => 1])->assertUnauthorized();
        $this->postJson('/api/verify-otp', ['id' => 1, 'otp' => '123456'])->assertUnauthorized();
    }

    public function test_send_uses_token_user_and_returns_no_code(): void
    {
        $this->fakeSms();
        $victim = $this->makeInspector(['mobile' => '07999999999']);
        $me = $this->signIn();

        $this->postJson('/api/send-sms', ['id' => $victim->id])
            ->assertOk()
            ->assertJsonMissingPath('otp');

        $this->assertSame('07111111111', $this->texts[0]['to']);
        $this->assertNull(DB::table('users')->where('id', $me->id)->value('otp'));
    }

    public function test_correct_code_verifies_once(): void
    {
        $this->fakeSms();
        $me = $this->signIn();
        $code = $this->requestCode();

        $this->postJson('/api/verify-otp', ['otp' => $code])
            ->assertOk()
            ->assertJsonStructure(['status', 'otp_verified_at', 'otp', 'message'])
            ->assertJsonPath('otp', (int) $code);
        $this->assertNotNull(DB::table('users')->where('id', $me->id)->value('otp_verified_at'));

        $this->postJson('/api/verify-otp', ['otp' => $code])->assertUnprocessable();
    }

    public function test_code_expires(): void
    {
        $this->fakeSms();
        $this->signIn();
        $code = $this->requestCode();

        $this->travel(601)->seconds();

        $this->postJson('/api/verify-otp', ['otp' => $code])->assertUnprocessable();
    }

    public function test_five_wrong_tries_discard_the_code(): void
    {
        $this->fakeSms();
        $this->signIn();
        $code = $this->requestCode();
        $wrong = $code === '111111' ? '222222' : '111111';

        foreach (range(1, 5) as $try) {
            $this->postJson('/api/verify-otp', ['otp' => $wrong])
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Invalid OTP, please try again.');
        }

        $this->postJson('/api/verify-otp', ['otp' => $code])->assertUnprocessable();
    }

    public function test_resend_replaces_the_code(): void
    {
        $this->fakeSms();
        $this->signIn();
        $old = $this->requestCode();
        $new = $this->requestCode();

        if ($old !== $new) {
            $this->postJson('/api/verify-otp', ['otp' => $old])->assertUnprocessable();
        }
        $this->postJson('/api/verify-otp', ['otp' => $new])->assertOk();
    }

    public function test_provider_failure_hides_details(): void
    {
        $this->mock(VonageSmsService::class)->shouldReceive('sendSms')->andThrow(new \Exception('secret'));
        $this->signIn();

        $this->postJson('/api/send-sms')
            ->assertStatus(500)
            ->assertExactJson(['status' => 'error', 'message' => 'Failed to send SMS.']);
    }

    private function fakeSms(): void
    {
        $this->mock(VonageSmsService::class)->shouldReceive('sendSms')->andReturnUsing(function (string $to, string $message) {
            preg_match('/\b\d{6}\b/', $message, $m);
            $this->texts[] = ['to' => $to, 'code' => $m[0]];
        });
    }

    private function signIn(): User
    {
        $user = $this->makeInspector(['mobile' => '07111111111']);
        Sanctum::actingAs($user);

        return $user;
    }

    private function requestCode(): string
    {
        $this->postJson('/api/send-sms')->assertOk();

        return end($this->texts)['code'];
    }
}
