<?php

namespace App\Policies;

use App\Models\LeadSource;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Lead sources — सिर्फ़ current tenant के।
 * List: leads.view · Create / edit / delete: lead_sources.manage · Report: reports.view
 */
class LeadSourcePolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'leads.view');
    }

    public function create(User $user): Response
    {
        return $this->check($user, 'lead_sources.manage');
    }

    public function update(User $user, LeadSource $source): Response
    {
        return $this->check($user, 'lead_sources.manage', $source);
    }

    public function delete(User $user, LeadSource $source): Response
    {
        return $this->check($user, 'lead_sources.manage', $source);
    }

    public function viewReport(User $user): Response
    {
        return $this->check($user, 'reports.view');
    }
}
