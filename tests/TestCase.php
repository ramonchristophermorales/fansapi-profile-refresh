<?php

namespace Tests;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Real Redis (database 15) so locks and cooldowns behave as in production.
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();
        Http::preventStrayRequests();
    }

    protected function makeProfile(array $attributes = []): Profile
    {
        return Profile::create($attributes + [
            'account_id' => Account::firstOrCreate(['name' => 'test'])->id,
            'username' => 'example',
            'source' => 'sim',
        ]);
    }

    protected function fixture(string $name): string
    {
        return file_get_contents(base_path("tests/Fixtures/upstream/{$name}"));
    }
}
