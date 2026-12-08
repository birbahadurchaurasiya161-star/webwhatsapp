<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\LeadNote;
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
        return $this->checkVisible($user, 'leads.view', $record);
    }

    public function create(User $user): Response
    {
        return $this->check($user, 'leads.create');
    }

    public function update(User $user, Lead $record): Response
    {
        return $this->checkVisible($user, 'leads.update', $record);
    }

    public function delete(User $user, Lead $record): Response
    {
        return $this->checkVisible($user, 'leads.delete', $record);
    }

    /** दूसरे member को assign करना (खुद को assign / unassign के लिए update काफ़ी) */
    public function assign(User $user, ?Lead $record = null): Response
    {
        return $record ? $this->checkVisible($user, 'leads.assign', $record) : $this->check($user, 'leads.assign');
    }

    public function export(User $user): Response
    {
        return $this->check($user, 'leads.export');
    }

    /** Note: सिर्फ़ लिखने वाला edit करे; delete लिखने वाला या leads.delete वाला */
    public function updateNote(User $user, Lead $record, LeadNote $note): Response
    {
        if ($note->lead_id !== $record->getKey() || ! $note->belongsToCurrentTenant()) {
            return Response::denyAsNotFound();
        }

        return $note->user_id === $user->getKey()
            ? $this->checkVisible($user, 'leads.view', $record)
            : Response::deny('You can only edit your own notes.');
    }

    public function deleteNote(User $user, Lead $record, LeadNote $note): Response
    {
        if ($note->lead_id !== $record->getKey() || ! $note->belongsToCurrentTenant()) {
            return Response::denyAsNotFound();
        }

        return $note->user_id === $user->getKey()
            ? $this->checkVisible($user, 'leads.view', $record)
            : $this->checkVisible($user, 'leads.delete', $record);
    }
}
