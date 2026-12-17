<?php

namespace App\Domains\Payment\DTOs;

final readonly class ChargeFacts
{
    public function __construct(
        public string $id,
        public ?string $paymentIntentId,
        public int $amount,
        public string $currency,
        public string $account,
        public bool $livemode,
        public ?string $invoiceId = null,
        public ?string $cardBrand = null,
        public ?string $cardLastFour = null,
    ) {}
}
