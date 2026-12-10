<?php

namespace App\Sync\Filtering;

enum MatchMode: string
{
    /** Every rule must pass. */
    case All = 'all';

    /** At least one rule must pass. */
    case Any = 'any';
}
