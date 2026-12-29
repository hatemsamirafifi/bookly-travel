<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class MissingCommissionSnapshotException extends ConflictHttpException
{
    public const ERROR_CODE = 'PRE_PHASE_F_SNAPSHOT_UNAVAILABLE';

    public function __construct(
        string $message = 'No immutable booking commission snapshot exists for this pre-Phase-F booking.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
