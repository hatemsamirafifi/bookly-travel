<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class CommissionRuleImmutableException extends ConflictHttpException
{
    public const ERROR_CODE = 'COMMISSION_RULE_IMMUTABLE';

    public function __construct(string $message = 'The commission rule cannot be modified in its current status.', ?Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
