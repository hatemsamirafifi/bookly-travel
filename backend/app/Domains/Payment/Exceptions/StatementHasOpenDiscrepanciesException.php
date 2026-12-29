<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class StatementHasOpenDiscrepanciesException extends UnprocessableEntityHttpException
{
    public const ERROR_CODE = 'STATEMENT_HAS_OPEN_DISCREPANCIES';

    public function __construct(
        string $message = 'Settlement statement cannot be issued while open critical reconciliation exceptions exist.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
