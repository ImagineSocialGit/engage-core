<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginThrottlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_login_attempts_are_rate_limited(): void
    {
        config([
            'security.crm_login.max_attempts' => 2,
            'security.crm_login.decay_seconds' => 60,
        ]);

        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('correct-password'),
        ]);

        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        // A third invalid password fails even without throttling. A valid
        // password must also be refused once the allowed attempts are spent.
        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_successful_login_clears_rate_limiter(): void
    {
        config([
            'security.crm_login.max_attempts' => 2,
            'security.crm_login.decay_seconds' => 60,
        ]);

        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('correct-password'),
        ]);

        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();

        // A successful login resets the failure allowance. Another failure
        // must still leave room for a correct login under the two-attempt cap.
        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');
        $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
        ])->assertRedirect();
        $this->assertAuthenticated();
    }
}
