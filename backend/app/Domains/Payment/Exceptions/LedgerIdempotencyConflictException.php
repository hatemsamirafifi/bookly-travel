<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class LedgerIdempotencyConflictException extends ConflictHttpException
{
    public const ERROR_CODE = 'LEDGER_IDEMPOTENCY_CONFLICT';

    public function __construct(
        string $message = 'Conflicting financial facts detected for an existing supplier earning ledger entry.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
