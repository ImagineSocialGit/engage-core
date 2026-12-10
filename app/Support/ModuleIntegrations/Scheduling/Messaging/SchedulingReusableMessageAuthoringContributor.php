<?php

namespace App\Support\ModuleIntegrations\Scheduling\Messaging;

use App\Modules\Messaging\Support\BusinessMessageAuthoringContributor;

final class SchedulingReusableMessageAuthoringContributor extends BusinessMessageAuthoringContributor
{
    protected const MODULE = 'scheduling';
    protected const LABEL = 'Scheduling';
    protected const HELP = 'Prepare appointment confirmations, reminders and follow-ups.';
    protected const SCOPE = 'scheduling_appointments';
    protected const SURFACE = 'scheduling_appointments';
    protected const DISPATCH = 'scheduling_appointment';
    protected const CHANNELS = ['email', 'sms'];
    protected const USES = [
        'confirmation' => ['Confirm an appointment', 'Tell someone their appointment has been booked.', 'appointment_confirmation', 'confirmation_messages'],
        'reminder' => ['Remind someone about an appointment', 'Remind someone when and where their upcoming appointment takes place.', 'appointment_reminder', 'reminders'],
        'follow_up' => ['Follow up after an appointment', 'Send a service-related follow-up after an appointment.', 'appointment_follow_up', 'post_event'],
    ];
}
