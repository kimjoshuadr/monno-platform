<?php

namespace HiEvents\DomainObjects\Status;

enum GanapPaymentStatus: string
{
    case PENDING = 'PENDING';
    case PAID = 'PAID';
    case AMOUNT_MISMATCH = 'AMOUNT_MISMATCH';

    public function isPaid(): bool
    {
        return $this === self::PAID;
    }
}
