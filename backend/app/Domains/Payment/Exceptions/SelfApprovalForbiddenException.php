<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class SelfApprovalForbiddenException extends AccessDeniedHttpException
{
    public const ERROR_CODE = 'SELF_APPROVAL_FORBIDDEN';

    public function __construct(
        string $message = 'Maker/Checker separation forbids the proposer from reviewing their own financial adjustment.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
