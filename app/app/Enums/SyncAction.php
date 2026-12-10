<?php

namespace App\Enums;

enum SyncAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Skip = 'skip';
}
