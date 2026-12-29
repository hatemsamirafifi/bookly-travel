<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class StatementNotFiscalInvoiceException extends UnprocessableEntityHttpException
{
    public const ERROR_CODE = 'STATEMENT_NOT_FISCAL_INVOICE';

    public function __construct(
        string $message = 'Monthly settlement statements are non-fiscal operational summaries and cannot be issued as tax invoices (F5 gate).',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
