<?php

use Illuminate\Support\Facades\Storage;

it('reports the API and its services as healthy', function () {
    Storage::fake('s3');

    $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database.ok', true)
        ->assertJsonPath('checks.redis.ok', true)
        ->assertJsonPath('checks.storage.ok', true);
});
