<?php

namespace HiEvents\Services\Domain\Payment\Ganap\DTOs;

enum GanapRedirectKind: string
{
    case URL = 'url';
    case QR_PAYLOAD = 'qr_payload';
    case QR_IMAGE = 'qr_image';
}
