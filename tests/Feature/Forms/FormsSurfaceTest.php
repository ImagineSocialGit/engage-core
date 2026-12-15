<?php

namespace Tests\Feature\Forms;

use App\Models\User;
use App\Modules\Forms\Models\FormDefinition;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormVersion;
use App\Modules\Forms\Services\FormsSurfaceReadService;
use App\Support\ModuleIntegrations\Forms\FormSubmissionConsentBridge;
use App\Support\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\UsesExternalFormsCaller;
use Tests\TestCase;

class FormsSurfaceTest extends TestCase
{
    use RefreshDatabase;
    use UsesExternalFormsCaller;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('modules.enabled', ['forms', 'messaging']);
        config()->set('messaging.consent_domains', [
            'marketing' => [
                'topic' => 'marketing communications',
                'scopes' => [],
                'scope_prefixes' => [],
                'opt_in' => [],
            ],
        ]);
        config()->set('messaging.consent.channel_purpose_domains', [
            'email' => [
                'marketing' => 'marketing',
            ],
        ]);
        $this->configureExternalFormsCaller('engage_sites', 'https://example.com', ['artist_updates'], ['example.com', 'updates.example.com']);

        $this->app->forgetInstance(FormSubmissionConsentBridge::class);
    }


    public function test_forms_navigation_is_present_only_when_the_module_is_enabled(): void
    {
        $enabledItems = collect(app(ModuleManager::class)->navigationItems());

        $this->assertSame(
            'crm.forms.index',
            $enabledItems->firstWhere('module', 'forms')['route'] ?? null,
        );

        config()->set('modules.enabled', ['core']);

        $disabledItems = collect(app(ModuleManager::class)->navigationItems());

        $this->assertNull($disabledItems->firstWhere('module', 'forms'));

        $this->actingAs(User::factory()->create())
            ->get(route('crm.forms.index'))
            ->assertNotFound();
    }

    public function test_hosted_only_form_has_direct_links_even_when_external_intake_is_disabled(): void
    {
        $this->withoutVite();
        config()->set('modules.enabled', ['forms']);
        config()->set('forms.external_intake.enabled', false);
        config()->set('human_verification.enabled', false);
        $form = $this->publishedForm('lifecycle_intake', [
            'public' => ['hosted' => ['enabled' => true]],
        ]);
        $submission = FormSubmission::factory()->forVersion($form->currentVersion)->create();
        $other = $this->publishedForm('not_available', []);
        FormSubmission::factory()->forVersion($other->currentVersion)->create();

        $hostedUrl = rtrim(config('forms.public.url'), '/').'/lifecycle-intake';
        $submissionsUrl = route('crm.forms.submissions.index', ['formDefinition' => $form->key]);

        $response = $this->actingAs(User::factory()->create())
            ->get(route('crm.forms.index'));

        $response->assertOk()
            ->assertSee('href="'.e($hostedUrl).'"', false)
            ->assertSee('href="'.e($submissionsUrl).'"', false);
        $overview = $response->viewData('overview');
        $this->assertSame(1, $overview['form_count']);
        $this->assertSame(1, $overview['domain_count']);
        $this->assertSame($hostedUrl, $overview['forms'][0]['hosted_url']);
        $this->assertSame([], $overview['forms'][0]['domains']);

        $this->get($submissionsUrl)->assertOk()
            ->assertViewHas('submissions', fn ($submissions) => $submissions->total() === 1
                && (int) $submissions->first()['id'] === (int) $submission->getKey());
        $this->get($hostedUrl)->assertOk()
            ->assertViewHas('form', fn (array $presentation) => $presentation['key'] === $form->key);
    }

    public function test_external_only_forms_keep_submissions_links_without_inventing_hosted_urls(): void
    {
        $this->withoutVite();
        $form = $this->publishedForm('artist_updates', $this->submissionSettings());
        $submissionsUrl = route('crm.forms.submissions.index', ['formDefinition' => $form->key]);
        $hostedUrl = rtrim(config('forms.public.url'), '/').'/artist-updates';

        $response = $this->actingAs(User::factory()->create())
            ->get(route('crm.forms.index'));
        $response->assertOk()
            ->assertSee('href="'.e($submissionsUrl).'"', false)
            ->assertDontSee('href="'.e($hostedUrl).'"', false);
        $overview = $response->viewData('overview');
        $this->assertSame(1, $overview['form_count']);
        $this->assertSame(2, $overview['domain_count']);
        $this->assertSame(['example.com', 'updates.example.com'], $overview['forms'][0]['domains']);
        $this->assertNull($overview['forms'][0]['hosted_url']);
    }

    public function test_dual_surface_form_is_listed_once_with_configured_hosted_scheme_and_port(): void
    {
        $origin = 'https://'.config('forms.public.host').':8443';
        config()->set('forms.public.url', $origin);
        $this->publishedForm('artist_updates', [
            ...$this->submissionSettings(),
            'public' => ['hosted' => ['enabled' => true]],
        ]);

        $overview = app(FormsSurfaceReadService::class)->read();
        $this->assertSame(1, $overview['form_count']);
        $this->assertSame(3, $overview['domain_count']);
        $this->assertSame($origin.'/artist-updates', $overview['forms'][0]['hosted_url']);
        $this->assertSame(['example.com', 'updates.example.com'], $overview['forms'][0]['domains']);
    }

    public function test_invalid_external_configuration_does_not_hide_valid_hosted_forms(): void
    {
        $this->withoutVite();
        config()->set('forms.external_intake.clients', []);
        $this->publishedForm('artist_updates', $this->submissionSettings());
        $this->publishedForm('lifecycle_intake', ['public' => ['hosted' => ['enabled' => true]]]);
        $hostedUrl = rtrim(config('forms.public.url'), '/').'/lifecycle-intake';

        $response = $this->actingAs(User::factory()->create())->get(route('crm.forms.index'));
        $response->assertOk()
            ->assertSee('data-forms-state="configuration-invalid"', false)
            ->assertSee('href="'.e($hostedUrl).'"', false);
        $overview = $response->viewData('overview');
        $this->assertFalse($overview['configuration_valid']);
        $this->assertSame(['lifecycle_intake'], array_column($overview['forms'], 'key'));
        $this->assertSame([], $overview['forms'][0]['domains']);
    }

    public function test_unavailable_hosted_forms_are_not_advertised(): void
    {
        config()->set('forms.external_intake.enabled', false);
        $enabled = ['public' => ['hosted' => ['enabled' => true]]];
        $this->publishedForm('lifecycle_intake', $enabled);
        $this->publishedForm('private_intake', $enabled, public: false);
        $this->publishedForm('disabled_intake', ['public' => ['hosted' => ['enabled' => false]]]);
        $this->publishedForm('up', $enabled);
        $this->publishedForm('invalid__slug', $enabled);
        $this->publishedForm('invalid_layout', ['public' => ['hosted' => ['enabled' => true, 'heading' => []]]]);
        $this->publishedForm('inactive_intake', $enabled)->update(['status' => FormDefinition::STATUS_ARCHIVED]);
        FormDefinition::factory()->active()->public()->create(['key' => 'unpublished_intake']);

        $overview = app(FormsSurfaceReadService::class)->read();
        $this->assertSame(['lifecycle_intake'], array_column($overview['forms'], 'key'));

        config()->set('forms.public.url', null);
        $this->assertSame([], app(FormsSurfaceReadService::class)->read()['forms']);
    }

    public function test_missing_hosted_origin_does_not_remove_an_available_external_form(): void
    {
        config()->set('forms.public.url', null);
        $this->publishedForm('artist_updates', [
            ...$this->submissionSettings(),
            'public' => ['hosted' => ['enabled' => true]],
        ]);

        $overview = app(FormsSurfaceReadService::class)->read();
        $this->assertSame(['artist_updates'], array_column($overview['forms'], 'key'));
        $this->assertNull($overview['forms'][0]['hosted_url']);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function publishedForm(
        string $key,
        array $settings,
        bool $public = true,
    ): FormDefinition {
        $definition = FormDefinition::factory()->active()->create([
            'key' => $key,
            'is_public' => $public,
        ]);
        $version = FormVersion::factory()->published()->create([
            'form_definition_id' => $definition->getKey(),
            'version' => 1,
            'name' => str($key)->replace('_', ' ')->title()->toString(),
            'schema' => $this->schema(),
            'settings' => $settings,
        ]);

        $definition->forceFill([
            'current_form_version_id' => $version->getKey(),
        ])->save();

        return $definition->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function submissionSettings(): array
    {
        return [
            'submission' => [
                'contact' => [
                    'fields' => ['email' => 'email'],
                    'source' => 'engage_sites',
                    'subsource' => 'artist_updates',
                ],
                'tags' => [[
                    'field' => 'interests',
                    'values' => ['music' => 'interest:music'],
                ]],
                'consents' => [[
                    'field' => 'email_marketing_consent',
                    'channel' => 'email',
                    'purpose' => 'marketing',
                ]],
                'verification' => [
                    'required' => false,
                    'providers' => ['turnstile'],
                    'max_age_seconds' => 300,
                    'action' => 'artist_updates',
                    'require_hostname' => true,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'sections' => [[
                'key' => 'contact',
                'label' => 'Contact',
                'fields' => [
                    [
                        'key' => 'email',
                        'label' => 'Email',
                        'type' => 'email',
                        'required' => true,
                    ],
                    [
                        'key' => 'interests',
                        'label' => 'Interests',
                        'type' => 'checkboxes',
                        'required' => false,
                        'options' => [[
                            'value' => 'music',
                            'label' => 'Music',
                        ]],
                    ],
                    [
                        'key' => 'email_marketing_consent',
                        'label' => 'Email consent',
                        'type' => 'checkbox',
                        'required' => false,
                    ],
                ],
            ]],
        ];
    }
}