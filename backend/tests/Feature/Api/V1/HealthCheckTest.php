<?php

use Illuminate\Support\Facades\Redis;

it('returns API info at /api/v1', function () {
    $this->getJson('/api/v1')
        ->assertOk()
        ->assertJsonPath('version', 'v1')
        ->assertJsonStructure(['name', 'version', 'environment', 'server_time']);
});

it('reports healthy when database, redis and cache work', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.redis.status', 'ok')
        ->assertJsonPath('checks.cache.status', 'ok');
});

it('returns 503 when redis is down', function () {
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));

    $this->getJson('/api/v1/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.redis.status', 'fail')
        ->assertJsonPath('checks.database.status', 'ok');
});

it('returns 401 JSON for /api/v1/user without a token', function () {
    $this->get('/api/v1/user')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Unauthenticated.');
});

it('fails the mail check when production uses a fake mailer', function () {
    app()['env'] = 'production';
    config(['mail.default' => 'log', 'app.debug' => true]);

    $this->getJson('/api/v1/health')
        ->assertStatus(503)
        ->assertJsonPath('checks.mail.status', 'fail')
        ->assertJsonPath('checks.mail.error', 'Mailer "log" does not deliver emails in production.');

    config(['mail.default' => 'smtp']);
    $this->getJson('/api/v1/health')->assertJsonPath('checks.mail.status', 'ok');
});
