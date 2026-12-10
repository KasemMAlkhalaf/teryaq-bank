<?php

namespace App\Modules\Bills\Gateway;

use RuntimeException;

/** The biller answered, and the answer was no. */
class BillerException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
