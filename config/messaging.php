<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-channel messaging behavior
    |--------------------------------------------------------------------------
    */

    'recipient_models' => [
        App\Modules\Core\Models\Contact::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel availability
    |--------------------------------------------------------------------------
    |
    | This controls channel availability for UI/admin/client surfaces.
    |
    | runtime_supported means the code/runtime can handle the channel.
    | provider_enabled means a provider may be used for actual transport.
    | surfaces controls whether the channel appears in a specific UI surface.
    | purpose_scopes can restrict a channel to specific purpose/scope pairs.
    |
    | Hiding a channel here must not remove backend protections such as consent
    | gates, suppressions, revocations, STOP/HELP handling, or provider guards.
    |
    */

    'channel_availability' => [
        'email' => [
            'runtime_supported' => true,
            'provider_enabled' => true,
            'requires_explicit_opt_in' => false,

            'surfaces' => [
                'broadcasts' => true,
                'campaigns' => true,
                'contact_direct_messages' => true,
                'permission_invitations' => true,
                'webinar_registrations' => true,
                'webinar_waitlists' => true,
                'internal_notifications' => true,
                'route_send_message_points' => true,
                'scheduling_public_booking' => true,
                'scheduling_appointments' => true,
                'billing_invoices' => true,
                'form_submissions' => true,
                'commerce_orders' => true,
            ],

            'purpose_scopes' => [
                '*' => true,
            ],
        ],

        'sms' => [
            'runtime_supported' => true,
            'provider_enabled' => env('SMS_ENABLED', false),
            'requires_explicit_opt_in' => true,

            'surfaces' => [
                'broadcasts' => false,
                'campaigns' => true,
                'contact_direct_messages' => true,
                'permission_invitations' => false,
                'webinar_registrations' => true,
                'webinar_waitlists' => true,
                'internal_notifications' => false,
                'route_send_message_points' => true,
                'scheduling_public_booking' => true,
                'scheduling_appointments' => true,
            ],

            'purpose_scopes' => [
                '*' => true,
            ],
        ],
    ],

    'consent' => [
        'require_active_consent' => true,

        /*
        | Generic acknowledgement topics are keyed only by purpose. They are
        | copy/context fallbacks, never authorization boundaries. Module/client
        | consent domains may still provide a more specific human-readable
        | topic for known operational scopes.
        */
        'topic_defaults' => [
            'marketing' => 'marketing communications',
            'transactional' => 'service updates',
        ],

        /*
        | Optional channel + purpose mappings select acknowledgement/context
        | domains only. They do not participate in permission authorization.
        | Hard permission is always resolved by exact channel + purpose; message
        | scope remains message identity and consent capture/audit context.
        |
        | Example client override for acknowledgement topic resolution:
        | 'email' => ['marketing' => 'marketing'],
        | 'sms' => ['marketing' => 'marketing'],
        */
        'channel_purpose_domains' => [],

        /*
        | Generic consent acknowledgements are Messaging-owned system copy.
        | Module-owned consent domains supply the human-readable topic and may
        | override copy per channel/purpose from their own config when needed.
        |
        | These use :client_name and :consent_topic runtime markers rather than
        | Messaging template tokens, so consent acknowledgement copy does not
        | create cross-module token ownership requirements.
        */
        'opt_in_defaults' => [
            'email' => [
                'marketing' => [
                    'subject' => 'You’re subscribed',
                    'body' => 'You’re subscribed to receive marketing emails from :client_name related to :consent_topic. You can unsubscribe at any time.',
                    'queue' => 'opt_in_messages',
                ],
                'transactional' => [
                    'subject' => 'Your email updates are enabled',
                    'body' => 'You’re subscribed to receive email updates from :client_name related to :consent_topic.',
                    'queue' => 'opt_in_messages',
                ],
            ],

            'sms' => [
                'marketing' => [
                    'message' => 'You’re subscribed to receive marketing text messages from :client_name related to :consent_topic. Reply HELP for help. Msg & data rates may apply. Reply STOP to opt out.',
                    'queue' => 'opt_in_messages',
                ],
                'transactional' => [
                    'message' => 'You’re subscribed to receive text message updates from :client_name related to :consent_topic. Reply HELP for help. Msg & data rates may apply. Reply STOP to opt out.',
                    'queue' => 'opt_in_messages',
                ],
            ],
        ],
    ],

    'suppression' => [
        'enabled' => true,
    ],

    'scheduling' => [
        'dedupe_enabled' => true,
    ],

    'cta_tracking' => [
        'enabled' => true,
        'retention_days' => 180,
        'prune_batch_size' => 1000,
        'prune_max_rows_per_run' => 10000,
    ],

    'bulk_delivery' => [
        'chunk_size' => env('MESSAGING_BULK_CHUNK_SIZE', 100),
        'release_interval_seconds' => env('MESSAGING_BULK_RELEASE_INTERVAL_SECONDS', 15),
    ],

    'delivery' => [
        'claim_lease_seconds' => env('MESSAGING_DELIVERY_CLAIM_LEASE_SECONDS', 900),
        'stale_recovery_batch_size' => env('MESSAGING_DELIVERY_RECOVERY_BATCH_SIZE', 100),
        'pending_recovery_batch_size' => env('MESSAGING_PENDING_RECOVERY_BATCH_SIZE', 100),
        'pending_recovery_retry_seconds' => env('MESSAGING_PENDING_RECOVERY_RETRY_SECONDS', 300),
        'pending_message_overdue_grace_seconds' => env(
            'MESSAGING_PENDING_MESSAGE_OVERDUE_GRACE_SECONDS',
            300,
        ),
        'retry_backoff_seconds' => [60, 300],

        'provider_rate_limits' => [
            'cache_store' => env(
                'MESSAGING_PROVIDER_RATE_LIMIT_CACHE_STORE',
                env('CACHE_STORE', 'redis'),
            ),
            'email' => [
                'resend' => [
                    'enabled' => env('MESSAGING_RESEND_RATE_LIMIT_ENABLED', true),
                    'max_requests' => env('MESSAGING_RESEND_MAX_REQUESTS_PER_SECOND', 10),
                    'decay_seconds' => 1,
                    'scope' => env('MESSAGING_RESEND_RATE_LIMIT_SCOPE', 'team'),
                ],
            ],
            'sms' => [],
        ],

        'provider_idempotency' => [
            'email' => [
                'resend' => [
                    'enabled' => true,
                    'safe_retry_window_seconds' => 82800,
                ],
            ],
            'sms' => [],
        ],
    ],

    'internal_notifications' => [

        'email' => [
            'from_address' => env('INTERNAL_NOTIFICATION_FROM_ADDRESS')
                ?: env('MAIL_FROM_ADDRESS'),
            'from_name' => env('INTERNAL_NOTIFICATION_FROM_NAME')
                ?: env('MAIL_FROM_NAME')
                ?: config('app.name'),
        ],

        'sms' => [
            'from' => env('TELNYX_FROM_NOTIFICATIONS'),
        ],

        'inbound_replies' => [
            'default_team_member_email' => env('INBOUND_REPLY_DEFAULT_TEAM_MEMBER_EMAIL'),
        ],
    ],

    'composition' => require __DIR__.'/messaging/composition.php',

    'reply_profiles' => [],

    'inbound' => [
        'reply_correlation' => [
            'sms_lookback_days' => 90,
        ],

        'handlers' => [
            'sms' => [
                'consent_revocation' => [
                    App\Modules\InboundMessaging\Actions\Sms\Inbound\RevokeSmsConsentFromInboundMessageAction::class,
                ],

                'consent_grant' => [
                    App\Modules\InboundMessaging\Actions\Sms\Inbound\GrantSmsConsentFromInboundMessageAction::class,
                ],

                'help' => [
                    App\Modules\InboundMessaging\Actions\Sms\Inbound\RespondToSmsHelpInboundMessageAction::class,
                ],

                'normal_reply' => [],
            ],
        ],
    ],

];