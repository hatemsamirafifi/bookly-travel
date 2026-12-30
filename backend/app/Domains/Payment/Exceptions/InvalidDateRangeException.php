<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class InvalidDateRangeException extends UnprocessableEntityHttpException
{
    public const ERROR_CODE = 'INVALID_DATE_RANGE';

    public function __construct(
        string $message = 'Invalid UTC date range.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
