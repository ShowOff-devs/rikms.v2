<?php

namespace App\Exceptions;

use RuntimeException;

class AuthoritativeMainPdfException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
