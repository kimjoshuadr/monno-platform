<?php

namespace HiEvents\Services\Domain\Payment\Ganap\DTOs;

readonly class GanapCheckoutDTO
{
    public function __construct(
        public string $referenceNumber,
        public GanapRedirectDTO $redirect,
    ) {}
}
