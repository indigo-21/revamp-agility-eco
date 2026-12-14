<?php

namespace Tests\Feature\Api;

use App\Services\VonageSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_sixth_login_for_one_email_is_limited(): void
    {
        $this->makeInspector(['email' => 'pi@example.test']);
        $body = ['email' => 'pi@example.test', 'password' => 'wrong'];

        foreach (range(1, 5) as $try) {
            $this->postJson('/api/login-api', $body)->assertUnprocessable();
        }

        $this->postJson('/api/login-api', $body)->assertTooManyRequests();
    }

    public function test_rotating_ip_addresses_cannot_keep_guessing_one_email(): void
    {
        $this->makeInspector(['email' => 'pi@example.test']);
        $body = ['email' => 'pi@example.test', 'password' => 'wrong'];

        foreach (range(1, 10) as $try) {
            $this->postJson('/api/login-api', $body, ['X-Forwarded-For' => "10.0.0.{$try}"])->assertUnprocessable();
        }

        $this->postJson('/api/login-api', $body, ['X-Forwarded-For' => '10.0.0.99'])->assertTooManyRequests();
    }

    public function test_fourth_sms_in_a_minute_is_limited(): void
    {
        $this->mock(VonageSmsService::class)->shouldReceive('sendSms');
        Sanctum::actingAs($this->makeInspector());

        foreach (range(1, 3) as $try) {
            $this->postJson('/api/send-sms')->assertOk();
        }

        $this->postJson('/api/send-sms')->assertTooManyRequests();
    }

    public function test_eleventh_code_check_is_limited(): void
    {
        Sanctum::actingAs($this->makeInspector());

        foreach (range(1, 10) as $try) {
            $this->postJson('/api/verify-otp', ['otp' => '111111'])->assertUnprocessable();
        }

        $this->postJson('/api/verify-otp', ['otp' => '111111'])->assertTooManyRequests();
    }

    public function test_thirty_first_logout_is_limited(): void
    {
        foreach (range(1, 30) as $try) {
            $this->postJson('/api/logout-api')->assertOk();
        }

        $this->postJson('/api/logout-api')->assertTooManyRequests();
    }

    public function test_queue_routes_need_a_login(): void
    {
        $this->getJson('/api/queue-status')->assertUnauthorized();
        $this->postJson('/api/queue-count', ['count' => 1])->assertUnauthorized();
        $this->deleteJson('/api/queue-progress')->assertUnauthorized();
    }

    public function test_jobs_page_session_can_read_queue_status(): void
    {
        $this->actingAs($this->makeUser(), 'web')
            ->getJson('/api/queue-status', ['Referer' => 'http://localhost/job'])
            ->assertOk();
    }
}
