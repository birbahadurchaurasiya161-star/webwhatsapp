<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Contact — सिर्फ़ current tenant के records + role permission (contacts.*) */
class ContactPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'contacts.view');
    }

    public function view(User $user, Contact $record): Response
    {
        return $this->checkVisible($user, 'contacts.view', $record);
    }

    public function create(User $user): Response
    {
        return $this->check($user, 'contacts.create');
    }

    public function update(User $user, Contact $record): Response
    {
        return $this->checkVisible($user, 'contacts.update', $record);
    }

    public function delete(User $user, Contact $record): Response
    {
        return $this->checkVisible($user, 'contacts.delete', $record);
    }

    /** दूसरे member को owner बनाना (खुद के लिए update काफ़ी) */
    public function assign(User $user, ?Contact $record = null): Response
    {
        return $record ? $this->checkVisible($user, 'contacts.assign', $record) : $this->check($user, 'contacts.assign');
    }

    public function import(User $user): Response
    {
        return $this->check($user, 'contacts.import');
    }

    public function export(User $user): Response
    {
        return $this->check($user, 'contacts.export');
    }
}
