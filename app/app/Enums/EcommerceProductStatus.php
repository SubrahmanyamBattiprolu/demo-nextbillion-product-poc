<?php

namespace App\Enums;

enum EcommerceProductStatus: string
{
    case Active = 'active';
    case Draft = 'draft';
    case Archived = 'archived';
}
