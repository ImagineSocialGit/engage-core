<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CrmUserCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_add_creates_a_platform_login_without_creating_a_team_member(): void
    {
        $this->artisan('engage:user:add')
            ->expectsQuestion('Name', 'First Admin')
            ->expectsQuestion('Email', 'FIRST.ADMIN@example.com')
            ->expectsQuestion('Password', 'Strong-Test-Password-42!')
            ->expectsQuestion('Confirm password', 'Strong-Test-Password-42!')
            ->assertExitCode(0);

        $user = User::query()
            ->where('email', 'first.admin@example.com')
            ->sole();

        $this->assertSame('First Admin', $user->name);
        $this->assertTrue(Hash::check(
            'Strong-Test-Password-42!',
            $user->password,
        ));
        $this->assertTrue(Schema::hasTable('team_members'));
        $this->assertDatabaseCount('team_members', 0);
    }

    public function test_user_add_rejects_an_existing_email_without_changing_the_existing_password(): void
    {
        $user = User::factory()->create([
            'email' => 'existing@example.com',
            'password' => 'existing-password',
        ]);

        $existingPasswordHash = $user->password;

        $this->artisan('engage:user:add')
            ->expectsQuestion('Name', 'Replacement Admin')
            ->expectsQuestion('Email', 'existing@example.com')
            ->expectsQuestion('Password', 'Replacement-Password-42!')
            ->expectsQuestion('Confirm password', 'Replacement-Password-42!')
            ->expectsConfirmation('Try again?', 'no')
            ->assertExitCode(1);

        $user->refresh();

        $this->assertSame($existingPasswordHash, $user->password);
        $this->assertTrue(Hash::check(
            'existing-password',
            $user->password,
        ));
    }

    public function test_invalid_manual_password_can_be_corrected_in_the_same_command(): void
    {
        $this->artisan('engage:user:add')
            ->expectsQuestion('Name', 'Retry Admin')
            ->expectsQuestion('Email', 'retry@example.test')
            ->expectsQuestion('Password', 'password')
            ->expectsQuestion('Confirm password', 'password')
            ->expectsConfirmation('Try again?', 'yes')
            ->expectsQuestion('Password', 'Strong-Retry-Password-42!')
            ->expectsQuestion('Confirm password', 'Strong-Retry-Password-42!')
            ->assertExitCode(0);

        $this->assertTrue(Hash::check('Strong-Retry-Password-42!', User::query()->where('email', 'retry@example.test')->sole()->password));
    }

    public function test_default_login_is_local_only_and_does_not_reset_existing_users(): void
    {
        foreach (['testing', 'staging', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            config()->set('app.env', $environment);
            $this->artisan('engage:user:add', ['--local-default' => true])->assertExitCode(1);
            $this->assertDatabaseCount('users', 0);
        }
        $this->app->instance('env', 'local');
        config()->set('app.env', 'local');
        $this->artisan('engage:user:add', ['--local-default' => true])->assertExitCode(0);
        $user = User::query()->sole();
        $this->assertSame(\App\Support\Users\CrmUserManager::LOCAL_DEFAULT_EMAIL, $user->email);
        $this->assertTrue(Hash::check('password', $user->password));
        $user->forceFill(['password' => 'Existing-Strong-Password-42!'])->save();
        $hash = $user->password;
        $this->artisan('engage:user:add', ['--local-default' => true])->assertExitCode(0);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_local_default_is_refused_for_a_nonlocal_database_connection(): void
    {
        $this->app->instance('env', 'local');
        config()->set('app.env', 'local');
        config()->set('database.connections.remote_default_probe', [
            'driver' => 'mysql', 'host' => 'remote.example.test',
            'database' => 'not_local', 'username' => 'fixture', 'password' => '',
        ]);
        $previous = config('database.default');
        config()->set('database.default', 'remote_default_probe');

        $this->expectException(\RuntimeException::class);
        try {
            \App\Support\Users\CrmUserManager::assertLocalDefaultAllowed();
        } finally {
            config()->set('database.default', $previous);
        }
    }

    public function test_invalid_reset_confirmation_can_be_retried(): void
    {
        $user = User::factory()->create(['email' => 'retry-reset@example.test']);
        $this->artisan('engage:user:password', ['email' => $user->email])
            ->expectsQuestion('New password', 'Strong-Reset-Password-42!')
            ->expectsQuestion('Confirm new password', 'wrong')
            ->expectsConfirmation('Try again?', 'yes')
            ->expectsQuestion('New password', 'Strong-Reset-Password-42!')
            ->expectsQuestion('Confirm new password', 'Strong-Reset-Password-42!')
            ->assertExitCode(0);
        $this->assertTrue(Hash::check('Strong-Reset-Password-42!', $user->fresh()->password));
    }

    public function test_user_password_resets_only_the_requested_users_password(): void
    {
        $user = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => 'old-password',
        ]);

        $otherUser = User::factory()->create([
            'email' => 'other@example.com',
            'password' => 'other-password',
        ]);

        $otherPasswordHash = $otherUser->password;

        $this->artisan('engage:user:password', [
            'email' => 'owner@example.com',
        ])
            ->expectsQuestion('New password', 'New-Owner-Password-42!')
            ->expectsQuestion('Confirm new password', 'New-Owner-Password-42!')
            ->assertExitCode(0);

        $user->refresh();
        $otherUser->refresh();

        $this->assertTrue(Hash::check(
            'New-Owner-Password-42!',
            $user->password,
        ));
        $this->assertSame(
            $otherPasswordHash,
            $otherUser->password,
        );
    }

    public function test_user_password_rejects_an_unknown_email(): void
    {
        $this->artisan('engage:user:password', [
            'email' => 'missing@example.com',
        ])
            ->expectsQuestion('New password', 'New-Owner-Password-42!')
            ->expectsQuestion('Confirm new password', 'New-Owner-Password-42!')
            ->expectsConfirmation('Try again?', 'no')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }
}