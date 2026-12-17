<?php

namespace App\Domains\Payment\DTOs;

final readonly class PaymentIntentState
{
    public function __construct(
        public string $status,
        public ?string $clientSecret,
    ) {}
}
