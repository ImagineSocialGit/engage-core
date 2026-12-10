<?php

namespace App\Support\ModuleIntegrations\Forms\Messaging;

use App\Modules\Messaging\Support\BusinessMessageAuthoringContributor;
use App\Support\TokenContracts\Contracts\TokenContextProvider;
use App\Support\TokenContracts\Contracts\TokenSourceProvider;
use App\Support\TokenContracts\Data\TokenSourceDefinition;
use App\Modules\Forms\Models\FormDefinition;

final class FormsReusableMessageAuthoringContributor extends BusinessMessageAuthoringContributor implements TokenContextProvider, TokenSourceProvider
{
    protected const MODULE = 'forms';
    protected const LABEL = 'Forms';
    protected const HELP = 'Prepare replies to contact inquiries and acknowledgments of newsletter signups or other form submissions.';
    protected const SCOPE = 'form_submissions';
    protected const SURFACE = 'form_submissions';
    protected const DISPATCH = 'forms_submission';
    protected const BUSINESS_FIELDS = ['form.name'];
    protected const USES = [
        'inquiry_response' => ['Respond to an inquiry', 'Acknowledge a contact or service inquiry received through a form.', 'form_inquiry_response', 'confirmation_messages'],
        'signup_confirmation' => ['Confirm a signup', 'Acknowledge a newsletter or other signup. This is not a promotional newsletter.', 'form_signup_confirmation', 'confirmation_messages'],
        'submission_confirmation' => ['Confirm a form submission', 'Let someone know their completed form was received.', 'form_submission_confirmation', 'confirmation_messages'],
    ];

    public function sources(): iterable
    {
        yield TokenSourceDefinition::modelColumn(
            token: 'form.name',
            owner: self::MODULE,
            label: 'Form name',
            description: 'The name of the form the person completed.',
            modelClass: FormDefinition::class,
            column: 'name',
            example: 'Contact inquiry',
        );
    }
}
