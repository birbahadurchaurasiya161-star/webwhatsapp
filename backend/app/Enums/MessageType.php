<?php

namespace App\Enums;

/** messages.type */
enum MessageType: string
{
    use EnumValues;

    case Text = 'text';
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Sticker = 'sticker';
    case Location = 'location';
    case Contacts = 'contacts';
    case Template = 'template';
    case Interactive = 'interactive';
    case Reaction = 'reaction';
    case System = 'system';
}
