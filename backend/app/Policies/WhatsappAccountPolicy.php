<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Auth\Access\Response;

/** WhatsApp accounts — देखना: whatsapp.view, जोड़ना/हटाना: whatsapp.manage */
class WhatsappAccountPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'whatsapp.view');
    }

    public function view(User $user, WhatsappAccount $record): Response
    {
        return $this->check($user, 'whatsapp.view', $record);
    }

    public function manage(User $user, ?WhatsappAccount $record = null): Response
    {
        return $this->check($user, 'whatsapp.manage', $record);
    }
}
