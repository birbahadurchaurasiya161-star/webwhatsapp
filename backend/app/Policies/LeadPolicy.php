<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Lead — सिर्फ़ current tenant के records + role permission (leads.*) */
class LeadPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'leads.view');
    }

    public function view(User $user, Lead $record): Response
    {
        return $this->check($user, 'leads.view', $record);
    }

    public function create(User $user): Response
    {
        return $this->check($user, 'leads.create');
    }

    public function update(User $user, Lead $record): Response
    {
        return $this->check($user, 'leads.update', $record);
    }

    public function delete(User $user, Lead $record): Response
    {
        return $this->check($user, 'leads.delete', $record);
    }
}
