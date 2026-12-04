<?php

namespace App\Enum;

enum DrawStatus: string
{
    case DRAFT = 'DRAFT';
    case ACTIVE = 'ACTIVE';
    case STOPPED = 'STOPPED';
    case COMPLETED = 'COMPLETED';
    case CANCELLED = 'CANCELLED';
}
