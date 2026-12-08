<?php

namespace App\Enums;

/** teams.assignment_strategy */
enum AssignmentStrategy: string
{
    use EnumValues;

    case Manual = 'manual';
    case RoundRobin = 'round_robin';
    case LeastBusy = 'least_busy';
}
