<?php

namespace App\Domains\Partner\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Domain HTTP exception carrying a stable Spec 031 `TEAM_*` error code.
 */
class TeamApiException extends HttpException
{
    /**
     * @param  array<string, mixed>  $headers
     */
    public function __construct(
        int $statusCode,
        public readonly string $errorCode,
        string $message,
        ?Throwable $previous = null,
        array $headers = [],
    ) {
        parent::__construct($statusCode, $message, $previous, $headers);
    }
}
