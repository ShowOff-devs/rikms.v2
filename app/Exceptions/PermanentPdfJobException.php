<?php

namespace App\Exceptions;

use RuntimeException;

class PermanentPdfJobException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The PDF parsing job cannot process the referenced document safely.');
    }
}
