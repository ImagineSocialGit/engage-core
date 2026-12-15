<?php

namespace App\Modules\Forms\Services;

use App\Modules\Forms\Data\ExternalFormIntakeClient;
use App\Modules\Forms\Data\PublishedForm;
use App\Modules\Forms\Models\FormDefinition;
use App\Support\ModuleIntegrations\Forms\Contracts\FormSubmissionAutomationWorkspace;
use App\Support\ModuleIntegrations\Forms\FormSubmissionConsentBridge;
use App\Support\Modules\ModuleManager;
use DomainException;
use Illuminate\Support\Facades\Route;
use Throwable;

final class FormsSurfaceReadService
{
    public function __construct(
        private readonly ExternalFormIntakeClientResolver $externalClients,
        private readonly PublishedFormResolver $publishedForms,
        private readonly FormSubmissionValidator $submissions,
        private readonly FormSubmissionContactMapper $contacts,
        private readonly FormSubmissionConsentIntentResolver $consentIntents,
        private readonly FormSubmissionConsentBridge $consentBridge,
        private readonly FormSubmissionAutomationWorkspace $automationWorkspace,
        private readonly FormSubmissionVerificationPolicy $verifications,
        private readonly ModuleManager $modules,
        private readonly HostedFormLayoutResolver $hostedLayouts,
    ) {}

    /**
     * @return array{
     *     external_intake_enabled: bool,
     *     configuration_valid: bool,
     *     form_count: int,
     *     domain_count: int,
     *     forms: array<int, array{
     *         key: string,
     *         name: string,
     *         description: ?string,
     *         version: int,
     *         domains: array<int, string>,
     *         hosted_url: ?string,
     *         outcome_keys: array<int, string>,
     *         after_submission: array<string, mixed>
     *     }>
     * }
     */
    public function read(): array
    {
        $externalIntakeEnabled = (bool) config('forms.external_intake.enabled', false);
        $configurationValid = true;
        $clients = [];

        if ($externalIntakeEnabled) {
            try {
                $clients = $this->externalClients->all();
            } catch (Throwable) {
                $configurationValid = false;
            }
        }

        $formKeys = collect($clients)
            ->flatMap(fn (ExternalFormIntakeClient $client): array => $client->allowedForms);
        $hostedOrigin = $this->hostedOrigin();

        // Hosted Forms do not require an external intake caller. Discover
        // their current definitions independently of external credentials.
        if ($hostedOrigin !== null) {
            $formKeys = $formKeys->merge(FormDefinition::query()
                ->where('status', FormDefinition::STATUS_ACTIVE)
                ->where('is_public', true)
                ->whereNotNull('current_form_version_id')
                ->pluck('key'));
        }

        $formKeys = $formKeys->unique()->values();
        $forms = [];

        foreach ($formKeys as $formKey) {
            $published = $this->acceptingPublishedForm((string) $formKey);

            if (! $published instanceof PublishedForm) {
                continue;
            }

            $acceptingClients = collect($clients)
                ->filter(fn (ExternalFormIntakeClient $client): bool => $client->allowsForm($published->key));
            $hostedUrl = $this->hostedUrl($published, $hostedOrigin);

            if ($acceptingClients->isEmpty() && $hostedUrl === null) {
                continue;
            }

            $domains = $acceptingClients
                ->flatMap(fn (ExternalFormIntakeClient $client): array => $client->domains)
                ->unique()
                ->sort(
                    static fn (string $left, string $right): int => strnatcasecmp(
                        $left,
                        $right,
                    ),
                )
                ->values()
                ->all();

            $forms[] = [
                'key' => $published->key,
                'name' => $published->name,
                'description' => $published->description,
                'version' => $published->versionNumber,
                'domains' => $domains,
                'hosted_url' => $hostedUrl,
                'outcome_keys' => $this->outcomeKeys($published),
                'after_submission' => $this->automationWorkspace->readForForm(
                    formKey: $published->key,
                    formName: $published->name,
                    contactAvailable: $this->mapsContact($published),
                ),
            ];
        }

        usort(
            $forms,
            static fn (array $left, array $right): int => strnatcasecmp(
                $left['name'],
                $right['name'],
            ),
        );

        return $this->result(
            externalIntakeEnabled: $externalIntakeEnabled,
            configurationValid: $configurationValid,
            forms: $forms,
        );
    }

    private function hostedOrigin(): ?string
    {
        $origin = config('forms.public.url');
        $route = Route::getRoutes()->getByName('forms.public.show');

        if (! is_string($origin) || $origin === '' || $route === null
            || ! in_array(parse_url($origin, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($origin, PHP_URL_HOST) !== $route->getDomain()
        ) {
            return null;
        }

        return rtrim($origin, '/');
    }

    private function hostedUrl(PublishedForm $form, ?string $origin): ?string
    {
        if ($origin === null) {
            return null;
        }

        // acceptingPublishedForm already validates the shared submission
        // contract. The hosted runtime additionally requires a valid layout.
        try {
            $layout = $this->hostedLayouts->resolve($form);
        } catch (DomainException) {
            return null;
        }

        if (! $layout['enabled'] || ! HostedFormSlug::accepts($layout['slug'])) {
            return null;
        }

        // Use the configured public scheme and port, not the CRM request's.
        return $origin.route('forms.public.show', ['formSlug' => $layout['slug']], false);
    }

    private function acceptingPublishedForm(string $formKey): ?PublishedForm
    {
        try {
            $form = $this->publishedForms->require(
                key: $formKey,
                publicOnly: true,
            );
            $this->submissions->validateConfiguration($form);
            $this->contacts->validateConfiguration($form);
            $intents = $this->consentIntents->resolve($form);
            $this->consentBridge->validateConfiguration($form, $intents);
            $this->verifications->validateConfiguration($form);

            return $form;
        } catch (Throwable) {
            return null;
        }
    }

    private function mapsContact(PublishedForm $form): bool
    {
        $submission = $form->settings['submission'] ?? [];

        return is_array($submission)
            && is_array($submission['contact'] ?? null);
    }

    /**
     * @return array<int, string>
     */
    private function outcomeKeys(PublishedForm $form): array
    {
        $submission = $form->settings['submission'] ?? [];
        $submission = is_array($submission) ? $submission : [];
        $outcomes = [];

        if (is_array($submission['contact'] ?? null)) {
            $outcomes[] = 'contact_upsert';
        }

        if (is_array($submission['tags'] ?? null)
            && $submission['tags'] !== []
        ) {
            $outcomes[] = 'contact_tags';
        }

        $outcomes[] = 'submission_review';

        if (is_array($submission['consents'] ?? null)
            && $submission['consents'] !== []
            && in_array(
                'messaging',
                $this->modules->enabledKeysWithDependencies(),
                true,
            )
        ) {
            $outcomes[] = 'consent_record';
        }

        return $outcomes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $forms
     * @return array<string, mixed>
     */
    private function result(
        bool $externalIntakeEnabled,
        bool $configurationValid,
        array $forms,
    ): array {
        return [
            'external_intake_enabled' => $externalIntakeEnabled,
            'configuration_valid' => $configurationValid,
            'form_count' => count($forms),
            'domain_count' => collect($forms)
                ->flatMap(static function (array $form): array {
                    $hostedHost = $form['hosted_url'] === null
                        ? null
                        : parse_url($form['hosted_url'], PHP_URL_HOST);

                    return is_string($hostedHost)
                        ? [...$form['domains'], $hostedHost]
                        : $form['domains'];
                })
                ->unique()
                ->count(),
            'forms' => $forms,
        ];
    }
}