<?php

namespace App\Enums;

enum ErpProductStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Discontinued = 'discontinued';
}
