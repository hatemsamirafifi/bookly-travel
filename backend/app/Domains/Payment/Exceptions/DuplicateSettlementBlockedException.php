<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class DuplicateSettlementBlockedException extends ConflictHttpException
{
    public const ERROR_CODE = 'DUPLICATE_SETTLEMENT_BLOCKED';

    public function __construct(
        string $message = 'Destination-charge bookings cannot receive a second platform transfer or payout.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
