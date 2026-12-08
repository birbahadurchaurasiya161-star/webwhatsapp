<?php

namespace App\Policies;

use App\Models\Integration;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Integrations (CRM, Google Sheets…) में API keys होती हैं — सिर्फ़ integrations.manage वाले (owner/admin) */
class IntegrationPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'integrations.manage');
    }

    public function view(User $user, Integration $record): Response
    {
        return $this->check($user, 'integrations.manage', $record);
    }
}
