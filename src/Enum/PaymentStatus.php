<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentStatus: string
{
    case CREATING = 'CREATING';
    case CREATE_FAILED = 'CREATE_FAILED';

    case WAITING = 'WAITING';
    case CONFIRMING = 'CONFIRMING';
    case CONFIRMED = 'CONFIRMED';
    case SENDING = 'SENDING';
    case PARTIALLY_PAID = 'PARTIALLY_PAID';
    case FINISHED = 'FINISHED';

    case FAILED = 'FAILED';
    case EXPIRED = 'EXPIRED';
    case REFUNDED = 'REFUNDED';

    case MANUAL_REVIEW = 'MANUAL_REVIEW';
}
