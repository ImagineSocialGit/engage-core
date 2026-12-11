<?php

namespace App\Console\Concerns;

use App\Support\Users\CrmPasswordPolicy;
use App\Support\Users\CrmUserManager;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Shared manual and local-default CRM onboarding for operator commands. */
trait CreatesCrmUsers
{
    private function createDefaultDevelopmentUser(CrmUserManager $users): int
    {
        try {
            $user = $users->createLocalDefault();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($user === null) {
            $this->info('Existing CRM users preserved; no default login was added.');
        } else {
            $this->info("Local development CRM user [{$user->email}] created (password: password).");
        }

        return self::SUCCESS;
    }

    private function promptForCrmUser(CrmUserManager $users, ?string $name = null, ?string $email = null): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Manual CRM user creation requires interactive input.');

            return self::FAILURE;
        }

        $this->info('CRM user creation');
        $this->line('Name: required, maximum 255 characters. Email: valid, unique, maximum 255 characters.');
        $this->line('Password: '.CrmPasswordPolicy::REQUIREMENTS);

        do {
            $name = $name ?? trim((string) $this->ask('Name'));
            $email = $email ?? trim((string) $this->ask('Email'));
            $password = (string) $this->secret('Password');
            $confirmation = (string) $this->secret('Confirm password');

            try {
                if ($password !== $confirmation) {
                    throw ValidationException::withMessages(['password' => 'Password confirmation does not match.']);
                }

                $user = $users->create(name: $name, email: $email, password: $password);
                $this->info("CRM user [{$user->email}] created.");

                return self::SUCCESS;
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->error($message);
                    }
                }
                // Explicit options are initial values, not unchangeable inputs.
                if (isset($exception->errors()['name'])) {
                    $name = null;
                }
                if (isset($exception->errors()['email'])) {
                    $email = null;
                }
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        } while ($this->confirm('Try again?', false));

        return self::FAILURE;
    }
}
