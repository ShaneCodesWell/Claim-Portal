<?php

namespace App\Exceptions;

class ClaimRuleException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}