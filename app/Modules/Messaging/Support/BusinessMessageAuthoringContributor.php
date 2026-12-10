<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Messaging\Contracts\ReusableMessageTemplateAuthoringOptionContributor;
use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringContext;
use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringOption;
use App\Modules\Messaging\Payloads\EmailPayload;
use App\Modules\Messaging\Payloads\SmsPayload;
use App\Modules\Messaging\Services\MessageChannelAvailability;
use App\Support\TokenContracts\Data\TokenContextDefinition;

/** Shared construction only; the integrating business module owns all use definitions. */
abstract class BusinessMessageAuthoringContributor implements ReusableMessageTemplateAuthoringOptionContributor
{
    protected const MODULE = '';
    protected const LABEL = '';
    protected const HELP = '';
    protected const SCOPE = '';
    protected const SURFACE = '';
    protected const DISPATCH = '';
    protected const CHANNELS = ['email'];
    protected const USES = [];
    protected const CONTACT_FIELDS = ['contact.first_name', 'contact.last_name', 'contact.name', 'contact.email', 'contact.phone'];
    protected const BUSINESS_FIELDS = [];

    public function __construct(private readonly MessageChannelAvailability $channels) {}

    public function options(): iterable
    {
        $available = $this->channels->visibleChannelsForSurface(
            surface: static::SURFACE,
            purpose: 'transactional',
            scope: static::SCOPE,
        );

        foreach (static::USES as $key => [$label, $help, $messageType, $queue]) {
            foreach (array_intersect(static::CHANNELS, $available) as $channel) {
                $contextKey = static::MODULE.'.'.$key;
                $channelLabel = $channel === 'email' ? 'Email' : 'Text message';

                yield new ReusableMessageTemplateAuthoringOption(
                    key: $contextKey.'.'.$channel,
                    label: $label.' — '.$channelLabel,
                    description: $help,
                    channel: $channel,
                    context: new ReusableMessageTemplateAuthoringContext(
                        contextKey: $contextKey,
                        purpose: 'transactional',
                        scope: static::SCOPE,
                        dispatchKey: static::DISPATCH,
                        messageType: $messageType,
                        payloadClass: $channel === 'email' ? EmailPayload::class : SmsPayload::class,
                        queue: $queue,
                        moduleKey: static::MODULE,
                        moduleLabel: static::LABEL,
                        surface: static::SURFACE,
                        groupKey: $contextKey,
                        groupLabel: $label,
                        usageType: static::MODULE.'_message_reuse',
                        selectionContexts: [$contextKey],
                        description: $help,
                    ),
                    namePlaceholder: $label,
                    showInComposer: true,
                    composerContextLabel: static::LABEL,
                    composerContextHelp: static::HELP,
                    composerPurposeKey: $key,
                    composerPurposeLabel: $label,
                    composerPurposeHelp: $help,
                );
            }
        }
    }

    /** For new authoring contexts only. Existing dispatch contexts are registered by their owner. */
    public function contexts(): iterable
    {
        yield new TokenContextDefinition(
            key: static::DISPATCH,
            owner: static::MODULE,
            description: static::HELP,
            sourceTokens: [...self::CONTACT_FIELDS, ...static::BUSINESS_FIELDS],
            channels: static::CHANNELS,
            purposes: ['transactional'],
            scopes: [static::SCOPE],
            surfaces: [static::SURFACE],
        );
    }
}
