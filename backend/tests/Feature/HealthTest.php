<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Needs the compose stack (Postgres, Redis) running. */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_everything_up(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.service', 'teryaq-bank-api')
            ->assertJsonPath('data.checks.database.status', 'up')
            ->assertJsonPath('data.checks.redis.status', 'up');
    }

    public function test_a_dependency_down_gives_503_without_leaking_details(): void
    {
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('boom: internal host redis-7'));

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.checks.redis.status', 'down');
        $this->assertStringNotContainsString('redis-7', $response->getContent());
    }
}
