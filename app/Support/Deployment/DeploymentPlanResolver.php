<?php

namespace App\Support\Deployment;

use App\Support\Deployment\Contracts\DeploymentPlanContributor;
use App\Support\Deployment\Contracts\DeploymentSetupContributor;
use App\Support\Deployment\Data\DeploymentPlan;
use App\Support\Deployment\Data\DeploymentSetupStep;
use App\Support\Deployment\Data\EnvironmentRequirement;
use App\Support\Deployment\Data\EnvironmentIntegrityFinding;
use App\Support\Deployment\Data\ResolvedDeploymentSetupStep;
use App\Support\Deployment\Data\ResolvedEnvironmentRequirement;
use App\Support\Environment\Data\EnvironmentVariableDefinition;
use App\Support\Environment\EnvironmentVariableCatalog;
use App\Support\Modules\ModuleManager;
use InvalidArgumentException;

final class DeploymentPlanResolver
{
    /**
     * @param iterable<int, DeploymentPlanContributor> $contributors
     */
    public function __construct(
        private readonly iterable $contributors,
        private readonly EnvironmentFileRepository $environmentFiles,
        private readonly ModuleManager $modules,
    ) {}

    public function resolve(): DeploymentPlan
    {
        $requirements = [];
        $owners = [];
        $setupSteps = [];
        $setupStepKeys = [];
        $environmentIntegrityFindings = [];
        $environmentDefinitions = EnvironmentVariableCatalog::definitions();

        // Inspect each persisted file once before evaluating contributors.
        // Keep parsing failures and duplicates as redacted blockers rather
        // than allowing a process environment to hide malformed file state.
        $persistedByScope = [];

        foreach ([
            EnvironmentVariableDefinition::SCOPE_ROOT,
            EnvironmentVariableDefinition::SCOPE_CLIENT,
        ] as $scope) {
            $inspection = $this->environmentFiles->inspectScope($scope);
            $persistedByScope[$scope] = $inspection['values'];

            foreach ($inspection['issues'] as $issue) {
                $definition = $environmentDefinitions[$issue['key']] ?? null;
                $environmentIntegrityFindings[] = new EnvironmentIntegrityFinding(
                    code: $issue['code'],
                    key: $issue['key'],
                    owner: $definition instanceof EnvironmentVariableDefinition
                        ? $definition->owner
                        : 'core',
                    scope: $scope,
                    line: $issue['line'],
                );
            }
        }

        foreach ($this->contributors as $contributor) {
            if (! $contributor instanceof DeploymentPlanContributor) {
                throw new InvalidArgumentException(sprintf(
                    'Deployment plan resolver received invalid contributor [%s].',
                    get_debug_type($contributor),
                ));
            }

            $owner = trim($contributor->owner());

            if ($owner === '') {
                throw new InvalidArgumentException(sprintf(
                    'Deployment plan contributor [%s] returned an empty owner.',
                    $contributor::class,
                ));
            }

            $owners[$owner] = true;

            foreach ($contributor->environmentRequirements() as $requirement) {
                if (! $requirement instanceof EnvironmentRequirement) {
                    throw new InvalidArgumentException(sprintf(
                        'Deployment plan contributor [%s] returned invalid environment requirement [%s].',
                        $contributor::class,
                        get_debug_type($requirement),
                    ));
                }

                $definition = $environmentDefinitions[$requirement->key] ?? null;

                if (! $definition instanceof EnvironmentVariableDefinition) {
                    $environmentIntegrityFindings[] = new EnvironmentIntegrityFinding(
                        code: EnvironmentIntegrityFinding::UNREGISTERED_REQUIREMENT,
                        key: $requirement->key,
                        owner: $owner,
                    );

                    continue;
                }

                if ($definition->owner !== $owner) {
                    throw new InvalidArgumentException(sprintf(
                        'Deployment contributor owner [%s] cannot claim environment key [%s] owned by [%s].',
                        $owner,
                        $definition->key,
                        $definition->owner,
                    ));
                }

                if ($requirement->provisionedAfterInstallation
                    && (! $definition->secret || $definition->scope !== EnvironmentVariableDefinition::SCOPE_CLIENT)) {
                    throw new InvalidArgumentException(
                        'Post-installation signing credentials must be client-owned secrets.',
                    );
                }

                if ($definition->secret && $requirement->expectedValue !== null) {
                    throw new InvalidArgumentException(
                        "Secret environment key [{$definition->key}] cannot declare an expected value in a deployment plan.",
                    );
                }

                if ($definition->secret && $requirement->allowedValues !== []) {
                    throw new InvalidArgumentException(
                        "Secret environment key [{$definition->key}] cannot declare allowed values in a deployment plan.",
                    );
                }

                if ($definition->secret && ($requirement->inputChoices !== []
                    || $requirement->standaloneDefault !== null || $requirement->preferredEndpointRole !== null)) {
                    throw new InvalidArgumentException(
                        "Secret environment key [{$definition->key}] cannot declare public input guidance.",
                    );
                }

                if (isset($requirements[$definition->key])) {
                    throw new InvalidArgumentException(
                        "Environment key [{$definition->key}] was contributed more than once.",
                    );
                }

                $requirements[$definition->key] = [$owner, $definition, $requirement];
            }

            if ($contributor instanceof DeploymentSetupContributor) {
                foreach ($contributor->setupSteps() as $step) {
                    if (! $step instanceof DeploymentSetupStep) {
                        throw new InvalidArgumentException(sprintf(
                            'Deployment setup contributor [%s] returned invalid setup step [%s].',
                            $contributor::class,
                            get_debug_type($step),
                        ));
                    }

                    if (isset($setupStepKeys[$step->key])) {
                        throw new InvalidArgumentException(
                            "Deployment setup step [{$step->key}] was contributed more than once.",
                        );
                    }

                    foreach ($step->environmentKeys as $environmentKey) {
                        if (! isset($environmentDefinitions[$environmentKey])) {
                            $environmentIntegrityFindings[] = new EnvironmentIntegrityFinding(
                                code: EnvironmentIntegrityFinding::UNREGISTERED_SETUP_KEY,
                                key: $environmentKey,
                                owner: $owner,
                                setupStep: $step->key,
                            );
                        }
                    }

                    $setupStepKeys[$step->key] = true;
                    $setupSteps[] = new ResolvedDeploymentSetupStep(
                        owner: $owner,
                        step: $step,
                    );
                }
            }
        }

        usort(
            $setupSteps,
            static fn (
                ResolvedDeploymentSetupStep $left,
                ResolvedDeploymentSetupStep $right,
            ): int => [
                $left->step->priority,
                $left->step->key,
            ] <=> [
                $right->step->priority,
                $right->step->key,
            ],
        );

        $resolved = [];

        foreach ($requirements as [$owner, $definition, $requirement]) {
            $resolved[] = $this->resolveRequirement(
                owner: $owner,
                definition: $definition,
                requirement: $requirement,
                persistedValues: $persistedByScope[$definition->scope],
            );
        }

        usort($resolved, static fn (
            ResolvedEnvironmentRequirement $left,
            ResolvedEnvironmentRequirement $right,
        ): int => [
            $left->definition->scope,
            $left->definition->key,
        ] <=> [
            $right->definition->scope,
            $right->definition->key,
        ]);

        $coveredOwners = array_keys($owners);
        sort($coveredOwners);

        // A value in the wrong file must not satisfy (or shadow) the declared
        // platform/client ownership contract. Read both persisted scopes only;
        // process environment variables cannot substitute for target-file state.
        foreach ([
            EnvironmentVariableDefinition::SCOPE_ROOT,
            EnvironmentVariableDefinition::SCOPE_CLIENT,
        ] as $scope) {
            foreach ($persistedByScope[$scope] as $key => $_value) {
                $definition = $environmentDefinitions[$key] ?? null;

                if ($definition instanceof EnvironmentVariableDefinition
                    && $definition->scope !== $scope
                ) {
                    $environmentIntegrityFindings[] = new EnvironmentIntegrityFinding(
                        code: EnvironmentIntegrityFinding::WRONG_SCOPE,
                        key: $key,
                        owner: $definition->owner,
                        scope: $scope,
                        expectedScope: $definition->scope,
                    );
                }
            }
        }

        usort(
            $environmentIntegrityFindings,
            static fn (
                EnvironmentIntegrityFinding $left,
                EnvironmentIntegrityFinding $right,
            ): int => [
                $left->code,
                $left->owner,
                $left->key,
                $left->scope ?? '',
                $left->setupStep ?? '',
            ] <=> [
                $right->code,
                $right->owner,
                $right->key,
                $right->scope ?? '',
                $right->setupStep ?? '',
            ],
        );

        // The module registry is the authority for what this selected client
        // can activate. A missing definition must not be mistaken for a
        // deployed capability merely because its key is selected.
        $knownModules = array_keys($this->modules->definitions());
        sort($knownModules, SORT_STRING);
        $selectedModules = $this->modules->enabledKeys();
        $enabledModules = $this->modules->enabledKeysWithDependencies();
        $missingModuleDefinitions = array_values(array_diff(
            $enabledModules,
            $knownModules,
        ));
        sort($missingModuleDefinitions, SORT_STRING);

        return new DeploymentPlan(
            environment: app()->environment(),
            clientKey: (string) config('client.key', ''),
            enabledModules: $enabledModules,
            environmentRequirements: $resolved,
            unusedEnvironmentKeys: $this->unusedEnvironmentKeys(
                coveredOwners: $coveredOwners,
                claimedKeys: array_keys($requirements),
                persistedByScope: $persistedByScope,
                environmentDefinitions: $environmentDefinitions,
            ),
            coveredOwners: $coveredOwners,
            setupSteps: $setupSteps,
            knownModules: $knownModules,
            selectedModules: $selectedModules,
            missingModuleDefinitions: $missingModuleDefinitions,
            environmentIntegrityFindings: $environmentIntegrityFindings,
        );
    }

    private function resolveRequirement(
        string $owner,
        EnvironmentVariableDefinition $definition,
        EnvironmentRequirement $requirement,
        array $persistedValues,
    ): ResolvedEnvironmentRequirement {
        $persisted = array_key_exists($definition->key, $persistedValues);
        $persistedValue = $persisted ? $persistedValues[$definition->key] : null;
        $hasPersistedValue = $persisted && $this->hasUsableValue($persistedValue);
        $mismatched = $hasPersistedValue
            && $requirement->expectedValue !== null
            && (string) $persistedValue !== $requirement->expectedValue;
        $invalidAllowedValue = $hasPersistedValue
            && $requirement->allowedValues !== []
            && ! in_array((string) $persistedValue, $requirement->allowedValues, true);
        $invalidValueRule = $hasPersistedValue
            && ! $this->matchesValueRule($persistedValue, $requirement->valueRule);
        $invalid = $invalidAllowedValue || $invalidValueRule;

        $status = match (true) {
            $hasPersistedValue && $mismatched
                => ResolvedEnvironmentRequirement::STATUS_MISMATCH,
            ($hasPersistedValue && $invalid)
                || ($requirement->provisionedAfterInstallation && $persisted && ! $hasPersistedValue)
                => ResolvedEnvironmentRequirement::STATUS_INVALID,
            $requirement->isRequired() && ! $persisted
                => ResolvedEnvironmentRequirement::STATUS_MISSING,
            $requirement->isRequired() && ! $hasPersistedValue
                => ResolvedEnvironmentRequirement::STATUS_UNRESOLVED,
            $requirement->requirement === EnvironmentRequirement::DEFAULTED && ! $hasPersistedValue
                => ResolvedEnvironmentRequirement::STATUS_DEFAULT,
            $requirement->requirement === EnvironmentRequirement::OPTIONAL && ! $hasPersistedValue
                => ResolvedEnvironmentRequirement::STATUS_OPTIONAL,
            default => ResolvedEnvironmentRequirement::STATUS_READY,
        };

        return new ResolvedEnvironmentRequirement(
            definition: $definition,
            requirement: $requirement,
            owner: $owner,
            status: $status,
            targetPath: $this->displayPath($this->environmentFiles->pathForScope($definition->scope)),
            persisted: $persisted,
        );
    }

    /**
     * Only report unused keys for owners with an active contributor. This avoids
     * false positives while deployment coverage is being added module-by-module.
     *
     * @param array<int, string> $coveredOwners
     * @param array<int, string> $claimedKeys
     * @param array<string, array<string, string>> $persistedByScope
     * @param array<string, EnvironmentVariableDefinition> $environmentDefinitions
     * @return array<int, string>
     */
    private function unusedEnvironmentKeys(
        array $coveredOwners,
        array $claimedKeys,
        array $persistedByScope,
        array $environmentDefinitions,
    ): array
    {
        $unused = [];
        $claimed = array_fill_keys($claimedKeys, true);
        $covered = array_fill_keys($coveredOwners, true);

        foreach ([
            EnvironmentVariableDefinition::SCOPE_ROOT,
            EnvironmentVariableDefinition::SCOPE_CLIENT,
        ] as $scope) {
            foreach ($persistedByScope[$scope] as $key => $_value) {
                if (isset($claimed[$key])) {
                    continue;
                }

                $definition = $environmentDefinitions[$key] ?? null;
                if (! $definition instanceof EnvironmentVariableDefinition) {
                    continue;
                }

                if (isset($covered[$definition->owner])) {
                    $unused[] = $key;
                }
            }
        }

        sort($unused);

        return array_values(array_unique($unused));
    }

    private function hasUsableValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        return ! is_string($value) || trim($value) !== '';
    }

    private function matchesValueRule(mixed $value, ?string $valueRule): bool
    {
        if ($valueRule === null) {
            return true;
        }

        return match ($valueRule) {
            EnvironmentRequirement::VALUE_RULE_HTTP_ORIGIN => $this->isHttpOrigin($value),
            EnvironmentRequirement::VALUE_RULE_EMAIL_DOMAIN => $this->isEmailDomain($value),
            EnvironmentRequirement::VALUE_RULE_POSITIVE_INTEGER => $this->isPositiveInteger($value),
            EnvironmentRequirement::VALUE_RULE_INTERNAL_SIGNING_CREDENTIAL => is_string($value)
                && preg_match('/\A[A-Za-z0-9_-]{64}\z/D', $value) === 1,
            default => false,
        };
    }

    private function isHttpOrigin(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $parts = parse_url(trim($value));

        if (! is_array($parts)) {
            return false;
        }

        $scheme = is_string($parts['scheme'] ?? null)
            ? strtolower(trim($parts['scheme']))
            : null;
        $host = is_string($parts['host'] ?? null)
            ? trim($parts['host'])
            : null;
        $path = is_string($parts['path'] ?? null)
            ? trim($parts['path'])
            : '';

        if (! in_array($scheme, ['http', 'https'], true)
            || $host === null
            || $host === ''
            || ! in_array($path, ['', '/'], true)
        ) {
            return false;
        }

        foreach (['user', 'pass', 'query', 'fragment'] as $unsupportedPart) {
            if (array_key_exists($unsupportedPart, $parts)) {
                return false;
            }
        }

        $port = $parts['port'] ?? null;

        return $port === null
            || (is_int($port) && $port >= 1 && $port <= 65535);
    }

    private function isEmailDomain(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $domain = strtolower(trim($value));

        if (str_contains($domain, '@')) {
            return false;
        }

        return filter_var(
            'route@'.$domain,
            FILTER_VALIDATE_EMAIL,
        ) !== false;
    }

    private function isPositiveInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);

        if (preg_match('/\A[1-9][0-9]*\z/D', $value) !== 1) {
            return false;
        }

        return filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        ) !== false;
    }

    private function displayPath(string $path): string
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base)
            ? substr($path, strlen($base))
            : $path;
    }
}