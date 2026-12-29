<?php

namespace App\Domains\Payment\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class UnsupportedExportFormatException extends UnprocessableEntityHttpException
{
    public const ERROR_CODE = 'UNSUPPORTED_EXPORT_FORMAT';

    public function __construct(
        string $message = 'Unsupported statement export format. Only pdf and csv are supported under OC-F-04.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
