<?php

namespace HiEvents\Exceptions\Ganap;

use Exception;
use Throwable;

class GanapApiException extends Exception
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?string $rawBody = null,
        public readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
