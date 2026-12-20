<?php

namespace HiEvents\Services\Domain\Payment\Ganap\DTOs;

readonly class GanapRedirectDTO
{
    public function __construct(
        public GanapRedirectKind $kind,
        public string $value,
        public ?string $payUrl = null,
    ) {}
}
