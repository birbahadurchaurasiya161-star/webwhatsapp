<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Task — सिर्फ़ current tenant के records + role permission (tasks.*) */
class TaskPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->check($user, 'tasks.view');
    }

    public function view(User $user, Task $task): Response
    {
        return $this->check($user, 'tasks.view', $task);
    }

    public function create(User $user): Response
    {
        return $this->check($user, 'tasks.create');
    }

    public function update(User $user, Task $task): Response
    {
        return $this->check($user, 'tasks.update', $task);
    }

    /** tasks.delete वाला कोई भी; बाकी सिर्फ़ अपना बनाया task */
    public function delete(User $user, Task $task): Response
    {
        $any = $this->check($user, 'tasks.delete', $task);
        if ($any->allowed() || $any->status() === 404) {
            return $any;
        }

        return $task->created_by === $user->getKey()
            ? $this->check($user, 'tasks.update', $task)
            : Response::deny('You can only delete tasks you created.');
    }

    /** दूसरे member को assign करना (खुद को assign / unassign के लिए update काफ़ी) */
    public function assign(User $user, ?Task $task = null): Response
    {
        return $this->check($user, 'tasks.assign', $task);
    }
}
