<?php

namespace App\Enums;

/** conversations.status */
enum ConversationStatus: string
{
    use EnumValues;

    case Open = 'open';
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Closed = 'closed';
}
