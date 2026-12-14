<?php

namespace Tests\Feature\ConfigGeneration;

use App\Modules\Webinars\Support\WebinarRegisterPageConfig;
use Illuminate\Support\Facades\Config;
use Tests\Support\AssertsWebinarRegistrationConsentContract;
use Tests\TestCase;

class WebinarRegistrationConsentContentConfigTest extends TestCase
{
    use AssertsWebinarRegistrationConsentContract;

    public function test_core_registration_defaults_enable_all_four_consent_fields(): void
    {
        Config::set('webinars.content', []);
        Config::set(
            'webinars.register.content',
            require base_path('config/webinars/register/content.php'),
        );
        Config::set('webinars.register.readiness-audit.content', []);

        $content = app(WebinarRegisterPageConfig::class)->content(
            page: 'register',
            seriesSlug: 'readiness-audit',
        );

        $this->assertSame([
            'transactional' => [
                'email' => true,
                'sms' => true,
                'registration_grants' => [],
            ],
            'marketing' => ['email' => true, 'sms' => true],
        ], data_get($content, 'registration.consents'));

        $this->assertRenderableRegistrationContract(
            $content['registration'],
            'core registration defaults',
        );
    }

    public function test_synthetic_client_registration_config_resolves_its_own_consent_contract(): void
    {
        $registration = $this->resolveRegistrationContent([
            'registration' => [
                'consents' => [
                    'transactional' => ['sms' => false],
                    'marketing' => ['combined' => true],
                ],
                'fields' => [
                    'marketing_consent_messages' => [
                        'combined' => [
                            'label' => 'Synthetic combined marketing consent',
                            'disclosure_refs' => ['fixture_terms'],
                        ],
                    ],
                ],
                'disclosures' => [
                    'items' => [
                        'fixture_terms' => ['text' => 'Synthetic disclosure'],
                    ],
                ],
                'legal_links' => [
                    'enabled' => true,
                    'links' => [
                        ['label' => 'Privacy', 'url' => 'https://fixture.example.test/privacy'],
                    ],
                ],
            ],
        ]);

        $this->assertRenderableRegistrationContract($registration, 'synthetic client contract');
        $this->assertTrue(data_get($registration, 'consents.transactional.email'));
        $this->assertFalse(data_get($registration, 'consents.transactional.sms'));
        $this->assertTrue(data_get($registration, 'consents.marketing.combined'));
        $this->assertSame(
            ['fixture_terms'],
            data_get($registration, 'fields.marketing_consent_messages.combined.disclosure_refs'),
        );
        $this->assertSame(
            'https://fixture.example.test/privacy',
            data_get($registration, 'legal_links.links.0.url'),
        );
    }

    public function test_synthetic_series_override_resolves_on_top_of_its_client_contract(): void
    {
        $registration = $this->resolveRegistrationContent(
            clientContent: [
                'series_overrides' => ['registration' => ['sections' => true]],
                'registration' => [
                    'consents' => ['marketing' => ['sms' => false]],
                    'fields' => [
                        'consent_messages' => ['email' => ['label' => 'Synthetic client email consent']],
                    ],
                ],
            ],
            seriesContent: [
                'registration' => [
                    'sections' => ['notifications' => ['title' => 'Synthetic series title']],
                    'consents' => ['marketing' => ['sms' => true]],
                ],
            ],
            seriesSlug: 'fixture-series',
        );

        $this->assertRenderableRegistrationContract($registration, 'synthetic series contract');
        $this->assertSame('Synthetic series title', data_get($registration, 'sections.notifications.title'));
        $this->assertSame(
            'Synthetic client email consent',
            data_get($registration, 'fields.consent_messages.email.label'),
        );
        $this->assertFalse(data_get($registration, 'consents.marketing.sms'));
    }

    public function test_disabled_consent_fields_do_not_require_unused_sections_or_copy(): void
    {
        Config::set('webinars.content', []);
        Config::set('webinars.register.content', [
            'registration' => [
                'consents' => [
                    'transactional' => ['email' => true, 'sms' => false],
                    'marketing' => ['email' => false, 'sms' => false],
                ],
                'consent_header' => [
                    'enabled' => false,
                ],
                'sections' => [
                    'notifications' => [
                        'title' => 'Email registration',
                    ],
                ],
                'fields' => [
                    'first_name' => ['label' => 'First name'],
                    'last_name' => ['label' => 'Last name'],
                    'email' => ['label' => 'Email'],
                    'phone' => ['label' => 'Phone'],
                    'consent_messages' => [
                        'email' => ['label' => 'Email me webinar details.'],
                    ],
                ],
                'legal_links' => [
                    'enabled' => false,
                    'links' => [],
                ],
            ],
        ]);
        Config::set('webinars.register.email-only.content', []);

        $resolved = app(WebinarRegisterPageConfig::class)->content(
            page: 'register',
            seriesSlug: 'email-only',
        );

        $this->assertRenderableRegistrationContract(
            $resolved['registration'],
            'transactional-email-only contract',
        );
    }

    public function test_client_policy_may_disable_every_registration_consent_field(): void
    {
        Config::set('webinars.content', []);
        Config::set('webinars.register.content', [
            'registration' => [
                'consents' => [
                    'transactional' => [
                        'email' => false,
                        'sms' => false,
                        'registration_grants' => [],
                        'required_channels' => [],
                    ],
                    'marketing' => [
                        'email' => false,
                        'sms' => false,
                    ],
                ],
                'consent_header' => [
                    'enabled' => false,
                ],
                'fields' => [
                    'first_name' => ['label' => 'First name'],
                    'last_name' => ['label' => 'Last name'],
                    'email' => ['label' => 'Email'],
                    'phone' => ['label' => 'Phone'],
                ],
                'legal_links' => [
                    'enabled' => false,
                    'links' => [],
                ],
            ],
        ]);
        Config::set('webinars.register.no-consent-fields.content', []);

        $resolved = app(WebinarRegisterPageConfig::class)->content(
            page: 'register',
            seriesSlug: 'no-consent-fields',
        );

        $this->assertRenderableRegistrationContract(
            $resolved['registration'],
            'client-controlled no-consent-fields contract',
        );

        $this->assertFalse(data_get($resolved, 'registration.consents.transactional.email'));
        $this->assertFalse(data_get($resolved, 'registration.consents.transactional.sms'));
        $this->assertFalse(data_get($resolved, 'registration.consents.marketing.email'));
        $this->assertFalse(data_get($resolved, 'registration.consents.marketing.sms'));
    }

    public function test_explicit_series_policy_can_allow_registration_copy_overrides(): void
    {
        Config::set('webinars.content', []);
        Config::set('webinars.register.content', [
            'series_overrides' => [
                'landing' => [],
                'registration' => [
                    'sections' => true,
                ],
            ],
            'registration' => [
                'consents' => [
                    'transactional' => ['email' => true, 'sms' => false],
                    'marketing' => ['email' => false, 'sms' => false],
                ],
                'sections' => [
                    'notifications' => [
                        'title' => 'Base delivery title',
                    ],
                ],
                'fields' => [
                    'phone' => [
                        'helper' => 'Base phone helper.',
                    ],
                    'consent_messages' => [
                        'email' => [
                            'label' => 'Base webinar email label.',
                        ],
                    ],
                ],
            ],
        ]);

        Config::set('webinars.register.client-series.content', [
            'registration' => [
                'sections' => [
                    'notifications' => [
                        'title' => 'Client-specific delivery title',
                    ],
                ],
            ],
        ]);

        $content = app(WebinarRegisterPageConfig::class)->content(
            page: 'register',
            seriesSlug: 'client-series',
        );

        $this->assertSame(
            'Client-specific delivery title',
            data_get($content, 'registration.sections.notifications.title'),
        );
        $this->assertSame(
            'Base webinar email label.',
            data_get($content, 'registration.fields.consent_messages.email.label'),
        );
        $this->assertSame(
            'Base phone helper.',
            data_get($content, 'registration.fields.phone.helper'),
        );
        $this->assertFalse(data_get($content, 'registration.consents.marketing.email'));
        $this->assertFalse(data_get($content, 'registration.consents.marketing.sms'));
    }
}
