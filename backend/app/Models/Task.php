<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * tasks 🏢 — To-do / follow-up; lead या contact (customer) से जुड़ा हो सकता है।
 * Status Completed होते ही completed_at; due / reminder बदला → reminder दोबारा जा सकता है।
 */
#[Fillable([
    'tenant_id', 'title', 'description', 'lead_id', 'contact_id', 'assigned_user_id', 'created_by',
    'completed_by', 'priority', 'status', 'due_at', 'reminder_at', 'reminder_sent_at', 'completed_at',
])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Task $task): void {
            if ($task->isDirty('status')) {
                $done = $task->status === TaskStatus::Completed;
                $task->completed_at = $done ? ($task->completed_at ?? now()) : null;
                if (! $done) {
                    $task->completed_by = null;
                }
            }

            if ($task->exists && $task->isDirty('reminder_at')) {
                $task->reminder_sent_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'priority' => TaskPriority::class,
            'due_at' => 'datetime',
            'reminder_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null && $this->due_at->isPast()
            && $this->status instanceof TaskStatus && $this->status->isOpen();
    }

    /** Reminder किसे — assigned member, वरना बनाने वाला */
    public function reminderRecipient(): ?User
    {
        return $this->assignedUser ?? $this->creator;
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
