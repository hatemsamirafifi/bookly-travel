<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class CommissionRuleOverlapException extends ConflictHttpException
{
    public const ERROR_CODE = 'COMMISSION_RULE_OVERLAP';

    public function __construct(string $message = 'Active commission rule interval overlaps an existing rule.', ?Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
