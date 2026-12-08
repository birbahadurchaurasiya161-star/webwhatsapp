<?php

namespace App\Enums;

/** lead_activities.type */
enum LeadActivityType: string
{
    use EnumValues;

    case Created = 'created';
    case Updated = 'updated';
    case StatusChanged = 'status_changed';
    case Assigned = 'assigned';
    case FollowUpSet = 'follow_up_set';
    case NoteAdded = 'note_added';
    case Converted = 'converted';
    case ReminderSent = 'reminder_sent';
    case TaskAdded = 'task_added';
    case TaskCompleted = 'task_completed';
    case Deleted = 'deleted';
}
