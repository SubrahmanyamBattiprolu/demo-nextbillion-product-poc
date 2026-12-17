<?php

namespace App\Sync\Push;

/** Why a product was not claimed for a push. */
enum UnclaimedReason: string
{
    /** The product has no recorded ERP data. */
    case Missing = 'missing';

    /** Another job holds the product. */
    case Busy = 'busy';

    /** Nothing needs pushing; the outcome is recorded. */
    case Settled = 'settled';
}
