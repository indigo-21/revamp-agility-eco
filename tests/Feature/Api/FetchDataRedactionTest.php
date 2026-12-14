<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class FetchDataRedactionTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_streamed_users_have_no_secrets(): void
    {
        $this->seedSecretUser();

        $response = $this->postJson('/api/fetch-data', ['table' => 'users'])->assertOk();

        $this->assertNoSecrets(json_decode($response->streamedContent(), true));
    }

    public function test_limited_users_have_no_secrets(): void
    {
        $this->seedSecretUser();

        $response = $this->postJson('/api/fetch-data', ['table' => 'users', 'limit' => 10])->assertOk();

        $this->assertNoSecrets($response->json());
    }

    private function seedSecretUser(): void
    {
        $inspector = $this->makeInspector();
        DB::table('users')->where('id', $inspector->id)->update(['otp' => 123456, 'remember_token' => 'secret-token']);
        Sanctum::actingAs($inspector);
    }

    private function assertNoSecrets(array $rows): void
    {
        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->assertSame('', $row['password']);
            $this->assertNull($row['remember_token']);
            $this->assertNull($row['otp']);
            $this->assertNotEmpty($row['email']);
        }
    }
}
