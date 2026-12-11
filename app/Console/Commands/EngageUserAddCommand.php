<?php

namespace App\Console\Commands;

use App\Console\Concerns\CreatesCrmUsers;
use App\Support\Users\CrmUserManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class EngageUserAddCommand extends Command
{
    use CreatesCrmUsers;

    protected $signature = 'engage:user:add
        {--name= : CRM user display name; prompts when omitted}
        {--email= : CRM user email; prompts when omitted}
        {--local-default : Create the fixed local development login only when no users exist}';

    protected $description = 'Create a CRM login user without depending on optional modules.';

    public function handle(CrmUserManager $users): int
    {
        if (! Schema::hasTable('users')) {
            $this->error(
                'The users table does not exist. Run engage:install or the platform migrations before creating CRM users.',
            );

            return self::FAILURE;
        }

        if ($this->option('local-default')) {
            if ($this->option('name') !== null || $this->option('email') !== null) {
                $this->error('--local-default cannot be combined with name or email overrides.');

                return self::FAILURE;
            }

            return $this->createDefaultDevelopmentUser($users);
        }

        return $this->promptForCrmUser($users, $this->stringOption('name'), $this->stringOption('email'));
    }

    private function stringOption(string $key): ?string
    {
        $value = $this->option($key);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
