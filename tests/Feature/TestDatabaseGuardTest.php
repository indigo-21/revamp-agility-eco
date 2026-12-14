<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestDatabaseGuardTest extends TestCase
{
    public function test_guard_rejects_a_non_test_database(): void
    {
        $this->expectException(\RuntimeException::class);
        TestCase::assertTestDatabase('agility_eco_production');
    }

    public function test_suite_runs_on_the_test_database(): void
    {
        $this->assertSame('agility_eco_test', DB::connection()->getDatabaseName());
    }
}
