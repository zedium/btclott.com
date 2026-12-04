<?php

namespace App\Enum;

enum TicketStatus: string
{
    case ACTIVE = 'ACTIVE';
    case CLAIMED = 'CLAIMED';
    case VOID = 'VOID';
}
