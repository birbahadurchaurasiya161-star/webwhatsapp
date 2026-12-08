<?php

namespace App\Enums;

/**
 * leads.status — New → Contacted → Interested → Qualified → Converted; Lost कभी भी।
 */
enum LeadStatus: string
{
    use EnumValues;

    case New = 'new';
    case Contacted = 'contacted';
    case Interested = 'interested';
    case Qualified = 'qualified';
    case Converted = 'converted';
    case Lost = 'lost';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Converted / Lost = बंद lead (follow-up reminder नहीं जाता) */
    public function isClosed(): bool
    {
        return $this === self::Converted || $this === self::Lost;
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => ! $s->isClosed())));
    }
}
