<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class StatementImmutableException extends ConflictHttpException
{
    public const ERROR_CODE = 'STATEMENT_IMMUTABLE';

    public function __construct(
        string $message = 'Issued or superseded settlement statements are immutable.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
