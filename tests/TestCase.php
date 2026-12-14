<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabase wipes whatever database is configured, so refuse anything
     * that is not clearly a test database before any test trait runs.
     */
    public static function assertTestDatabase(string $name): void
    {
        if (! str_ends_with($name, '_test')) {
            throw new \RuntimeException("Refusing to run tests against database [{$name}]. Its name must end in _test.");
        }
    }

    protected function setUpTraits()
    {
        static::assertTestDatabase((string) config('database.connections.'.config('database.default').'.database'));

        return parent::setUpTraits();
    }
}
