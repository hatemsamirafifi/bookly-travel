<?php

namespace App\Domains\Payment\DTOs;

final readonly class RefundFacts
{
    public function __construct(
        public string $id,
        public string $chargeId,
        public ?string $paymentIntentId,
        public int $amount,
        public string $currency,
        public string $account,
        public bool $livemode,
        public string $status,
    ) {}
}
