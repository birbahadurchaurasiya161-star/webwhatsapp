<?php

namespace App\Enums;

/** leads.status */
enum LeadStatus: string
{
    use EnumValues;

    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case Proposal = 'proposal';
    case Won = 'won';
    case Lost = 'lost';
}
