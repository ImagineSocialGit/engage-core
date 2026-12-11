<?php

namespace App\Console\Commands;

use App\Support\Users\CrmUserManager;
use App\Support\Users\CrmPasswordPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

final class EngageUserPasswordCommand extends Command
{
    protected $signature = 'engage:user:password
        {email? : Email address of the CRM user whose password should be reset}';

    protected $description = 'Reset a CRM user password through hidden terminal input.';

    public function handle(CrmUserManager $users): int
    {
        if (! Schema::hasTable('users')) {
            $this->error(
                'The users table does not exist. Run engage:install or the platform migrations before resetting CRM passwords.',
            );

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->error('CRM password reset requires interactive input.');

            return self::FAILURE;
        }

        $this->line('Email: an existing CRM login. New password: '.CrmPasswordPolicy::REQUIREMENTS);
        $email = trim((string) $this->argument('email'));

        do {
            $email = $email !== '' ? $email : trim((string) $this->ask('Email'));
            $password = (string) $this->secret('New password');
            $confirmation = (string) $this->secret('Confirm new password');

            try {
                if ($password !== $confirmation) {
                    throw ValidationException::withMessages(['password' => 'Password confirmation does not match.']);
                }
                $user = $users->resetPassword(email: $email, password: $password);
                $this->info("Password reset for CRM user [{$user->email}].");

                return self::SUCCESS;
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->error($message);
                    }
                }
                if (isset($exception->errors()['email'])) {
                    $email = '';
                }
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        } while ($this->confirm('Try again?', false));

        return self::FAILURE;
    }
}
