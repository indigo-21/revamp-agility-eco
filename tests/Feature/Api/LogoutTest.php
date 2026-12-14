<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_body_id_cannot_log_out_another_user(): void
    {
        $victim = $this->makeInspector();
        $victim->createToken('auth_token');

        $this->postJson('/api/logout-api', ['id' => $victim->id])
            ->assertOk()
            ->assertExactJson(['status' => true, 'message' => 'Logout successful']);

        $this->assertSame(1, $victim->tokens()->count());
    }

    public function test_valid_token_logs_out_its_owner(): void
    {
        $owner = $this->makeInspector();
        DB::table('users')->where('id', $owner->id)->update(['otp_verified_at' => now()]);
        $token = $owner->createToken('auth_token')->plainTextToken;

        $this->withToken($token)->postJson('/api/logout-api')->assertOk();

        $this->assertSame(0, $owner->tokens()->count());
        $this->assertNull(DB::table('users')->where('id', $owner->id)->value('otp_verified_at'));
    }

    public function test_stale_and_null_tokens_succeed(): void
    {
        foreach (['999|nope', 'null'] as $token) {
            $this->withToken($token)->postJson('/api/logout-api', ['id' => 999999])->assertOk();
        }
    }
}
