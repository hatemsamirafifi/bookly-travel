<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class AdjustmentAlreadyDecidedException extends ConflictHttpException
{
    public const ERROR_CODE = 'ADJUSTMENT_ALREADY_DECIDED';

    public function __construct(
        string $message = 'This financial adjustment has already been decided.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
