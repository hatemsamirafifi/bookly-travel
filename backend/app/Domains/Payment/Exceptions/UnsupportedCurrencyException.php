<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class UnsupportedCurrencyException extends UnprocessableEntityHttpException
{
    public const ERROR_CODE = 'UNSUPPORTED_CURRENCY';

    public function __construct(string $message = 'Unsupported or invalid ISO 4217 currency code.', ?Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
