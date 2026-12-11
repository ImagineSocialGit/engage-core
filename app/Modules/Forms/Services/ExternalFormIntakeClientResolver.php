<?php

namespace App\Modules\Forms\Services;

use App\Modules\Forms\Data\ExternalFormIntakeClient;
use InvalidArgumentException;

final class ExternalFormIntakeClientResolver
{
    private const ID_PATTERN = '/^[a-z][a-z0-9_.-]*$/';

    public function __construct(
        private readonly ExternalFormIntakeSigningCredentialResolver $credentials,
        private readonly ExternalFormIntakeDomainPolicy $domains,
    ) {}

    /**
     * @return array<int, string>
     */
    public function configuredClientIds(): array
    {
        return array_map(
            fn (mixed $clientId): string => $this->validatedClientId($clientId),
            array_keys($this->configuredClients()),
        );
    }

    /**
     * @return array<string, ExternalFormIntakeClient>
     */
    public function all(): array
    {
        $clients = [];

        foreach ($this->validatedConfigurations() as $clientId => $settings) {
            $secret = $this->credentials->resolve($clientId, $settings);
            if ($secret === null) {
                throw new InvalidArgumentException('External Forms intake credential is not installed.');
            }
            $clients[$clientId] = new ExternalFormIntakeClient(
                id: $clientId,
                secret: $secret,
                source: $settings['source'],
                provider: $settings['provider'],
                allowedForms: $settings['allowed_forms'],
                domains: $settings['domains'],
            );
        }

        return $clients;
    }

    /**
     * Non-secret metadata only; never creates an authenticating client.
     * @param list<string> $pendingManagedCredentialKeys
     * @return array<string, array<string, mixed>>
     */
    public function validationConfigurations(array $pendingManagedCredentialKeys): array
    {
        $clients = $this->validatedConfigurations();
        foreach ($clients as $clientId => $settings) {
            if (! in_array($settings['secret_env_key'], $pendingManagedCredentialKeys, true)
                && $this->credentials->resolve($clientId, $settings) === null) {
                throw new InvalidArgumentException('External Forms intake credential is not installed.');
            }
        }

        return $clients;
    }

    private function validatedConfigurations(): array
    {
        $clients = [];
        $providers = [];

        foreach ($this->configuredClients() as $clientId => $settings) {
            $client = $this->configuration($clientId, $settings);

            if (isset($providers[$client['provider']])) {
                throw new InvalidArgumentException(sprintf(
                    'External Forms intake clients [%s] and [%s] cannot share provider [%s].',
                    $providers[$client['provider']],
                    $clientId,
                    $client['provider'],
                ));
            }

            $providers[$client['provider']] = $clientId;
            $clients[$clientId] = $client;
        }

        return $clients;
    }

    public function find(string $clientId): ?ExternalFormIntakeClient
    {
        return $this->all()[$clientId] ?? null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function configuredClients(): array
    {
        $configured = config('forms.external_intake.clients', []);

        if (! is_array($configured) || $configured === []) {
            throw new InvalidArgumentException(
                'External Forms intake requires at least one configured client.',
            );
        }

        return $configured;
    }

    private function configuration(mixed $clientId, mixed $settings): array
    {
        $clientId = $this->validatedClientId($clientId);

        if (! is_array($settings)) {
            throw new InvalidArgumentException(
                "External Forms intake client [{$clientId}] must be an array.",
            );
        }

        $unknown = array_diff(
            array_keys($settings),
            ['source_platform', 'source_origin', 'secret_env_key', 'source', 'provider', 'allowed_forms', 'domains'],
        );

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'External Forms intake client [%s] contains unsupported setting [%s].',
                $clientId,
                (string) reset($unknown),
            ));
        }

        if (! $this->credentials->hasValidBinding($clientId, $settings)) {
            throw new InvalidArgumentException('External Forms intake caller binding is invalid.');
        }
        $source = $this->identity(
            $settings['source'] ?? null,
            "External Forms intake client [{$clientId}] source",
        );
        $provider = $this->identity(
            $settings['provider'] ?? null,
            "External Forms intake client [{$clientId}] provider",
        );
        $allowedForms = $settings['allowed_forms'] ?? null;

        if (! is_array($allowedForms) || $allowedForms === [] || ! array_is_list($allowedForms)) {
            throw new InvalidArgumentException(
                "External Forms intake client [{$clientId}] allowed_forms must be a non-empty list.",
            );
        }

        $normalizedForms = [];

        foreach ($allowedForms as $formKey) {
            if (! is_string($formKey)
                || preg_match(FormSchemaNormalizer::KEY_PATTERN, $formKey) !== 1
            ) {
                throw new InvalidArgumentException(
                    "External Forms intake client [{$clientId}] allowed_forms contains an invalid form key.",
                );
            }

            $normalizedForms[] = $formKey;
        }

        if (count($normalizedForms) !== count(array_unique($normalizedForms))) {
            throw new InvalidArgumentException(
                "External Forms intake client [{$clientId}] allowed_forms cannot contain duplicates.",
            );
        }

        return [
            'source_platform' => $settings['source_platform'],
            'secret_env_key' => $settings['secret_env_key'],
            'source' => $source,
            'provider' => strtolower($provider),
            'allowed_forms' => $normalizedForms,
            'domains' => $this->domains->normalize($settings['domains'] ?? [], $clientId),
        ];
    }

    private function validatedClientId(mixed $clientId): string
    {
        if (! is_string($clientId)
            || preg_match(self::ID_PATTERN, $clientId) !== 1
            || strlen($clientId) > 128
        ) {
            throw new InvalidArgumentException(
                'External Forms intake client IDs must begin with a lowercase letter and contain only lowercase letters, numbers, dots, underscores, or hyphens.',
            );
        }

        return $clientId;
    }

    private function identity(mixed $value, string $label): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException("{$label} must be a string.");
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 255) {
            throw new InvalidArgumentException(
                "{$label} must contain between 1 and 255 characters.",
            );
        }

        return $value;
    }
}