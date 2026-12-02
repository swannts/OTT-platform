<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_is_public_and_returns_success(): void
    {
        $this->get('/up')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_production_http_remains_forced_to_https_by_default(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['app.url' => 'https://api.example.test']);

        $this->get('http://api.example.test/up')
            ->assertRedirect('https://api.example.test/up');
    }

    public function test_local_production_http_opt_out_is_limited_to_local_hosts(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config([
            'app.url' => 'http://localhost:8000',
            'app.allow_insecure_local_http' => true,
        ]);

        $this->get('http://localhost/up')->assertOk();

        config(['app.url' => 'https://api.example.test']);
        $this->get('http://public.example.test/up')
            ->assertRedirect('https://public.example.test/up');
    }
}
