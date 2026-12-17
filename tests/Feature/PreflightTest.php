<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\ApiTestCase;

class PreflightTest extends ApiTestCase
{
    public function test_debug_mode_in_production_fails_the_check(): void
    {
        config(['app.env' => 'production', 'app.debug' => true]);

        $this->artisan('rishtahub:preflight')
            ->expectsOutputToContain('[FAIL] APP_DEBUG is off')
            ->assertFailed();
    }

    public function test_the_default_admin_password_is_caught(): void
    {
        User::factory()->admin()->create(['email' => 'boss@example.com', 'password' => 'admin123']);

        $this->artisan('rishtahub:preflight')
            ->expectsOutputToContain('[FAIL] No admin uses the default password')
            ->assertFailed();
    }

    public function test_a_strong_admin_passes_that_check(): void
    {
        User::factory()->admin()->create(['email' => 'boss@example.com', 'password' => 'a-long-unique-password-2026']);

        $this->artisan('rishtahub:preflight')
            ->expectsOutputToContain('[ OK ] No admin uses the default password');
    }
}
