<?php

namespace App\Support\Users;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class CrmUserManager
{
    /**
     * @throws ValidationException
     */
    public function create(
        string $name,
        string $email,
        string $password,
        string $roleKey = 'owner',
    ): User {
        return $this->createValidated($name, $email, $password, $roleKey);
    }

    public const LOCAL_DEFAULT_EMAIL = 'admin@example.test';

    public static function assertLocalDefaultAllowed(): void
    {
        if (! app()->runningInConsole() || ! app()->environment('local') || config('app.env') !== 'local') {
            throw new RuntimeException('The default development login is only available in the local console runtime.');
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql'
            || ! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('The default development login requires a local MySQL connection.');
        }
    }

    /** Never replace or reset an existing login, even on repeated bootstrap. */
    public function createLocalDefault(): ?User
    {
        self::assertLocalDefaultAllowed();

        if (User::query()->exists()) {
            return null;
        }

        return $this->createValidated('Development Admin', self::LOCAL_DEFAULT_EMAIL, 'password', 'owner', true);
    }

    private function createValidated(
        string $name,
        string $email,
        string $password,
        string $roleKey,
        bool $localDefault = false,
    ): User {
        $attributes = [
            'name' => trim($name),
            'email' => $this->normalizeEmail($email),
            'password' => $password,
            'role_key' => trim($roleKey),
        ];

        $validated = Validator::make($attributes, [
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email'),
            ],
            'password' => [
                'required',
                'string',
                $localDefault ? Rule::in(['password']) : CrmPasswordPolicy::rule(),
            ],
            'role_key' => [
                'required',
                'string',
                Rule::in(array_keys(config('access.roles', []))),
            ],
        ])->validate();

        $roleKey = $validated['role_key'];
        unset($validated['role_key']);

        return DB::transaction(function () use ($validated, $roleKey): User {
            $user = User::query()->create($validated);

            if (Schema::hasTable('user_access_profiles')) {
                DB::table('user_access_profiles')->insert([
                    'user_id' => $user->getKey(),
                    'role_key' => $roleKey,
                    'is_active' => true,
                    'capability_overrides' => null,
                    'meta' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $user;
        });
    }

    /**
     * @throws ValidationException
     */
    public function resetPassword(
        string $email,
        string $password,
    ): User {
        $attributes = [
            'email' => $this->normalizeEmail($email),
            'password' => $password,
        ];

        $validated = Validator::make($attributes, [
            'email' => [
                'required',
                'email',
                'max:255',
            ],
            'password' => [
                'required',
                'string',
                CrmPasswordPolicy::rule(),
            ],
        ])->validate();

        $user = User::query()
            ->where('email', $validated['email'])
            ->first();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'email' => sprintf(
                    'No CRM user exists with email [%s].',
                    $validated['email'],
                ),
            ]);
        }

        $user->forceFill([
            'password' => $validated['password'],
        ])->save();

        return $user->refresh();
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }
}