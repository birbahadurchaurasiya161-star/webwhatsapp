<?php

namespace App\Services\Automation;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;

/** एक trigger event का data (actions इसी पर चलते हैं) */
final class AutomationContext
{
    public function __construct(
        public string $trigger,
        public ?Conversation $conversation = null,
        public ?Contact $contact = null,
        public ?Lead $lead = null,
        public ?Message $message = null,
    ) {}
}
