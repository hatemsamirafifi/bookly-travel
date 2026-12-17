<?php

namespace App\Domains\Payment\Contracts;

use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\PaymentIntentState;
use App\Domains\Payment\DTOs\RefundFacts;

interface PaymentRecoveryGateway
{
    public function retrieveCharge(string $chargeId, string $account, bool $livemode): ?ChargeFacts;

    public function retrieveCaptureForIntent(string $intentId, string $account, bool $livemode): ?ChargeFacts;

    public function retrieveCaptureForInvoice(string $invoiceId, string $account, bool $livemode): ?ChargeFacts;

    public function paymentIntentRequestId(string $intentId, string $account, bool $livemode): ?string;

    public function retrieveIntentState(string $intentId, int $amount, string $currency, string $account, bool $livemode): ?PaymentIntentState;

    /** @return list<RefundFacts> */
    public function refundsForCharge(string $chargeId, string $account, bool $livemode): array;

    public function requestRefund(
        ChargeFacts $capture,
        string $key,
        ?int $amount,
        bool $reverse,
        bool $refundFee,
        bool $legacyIntentRequest = false,
    ): RefundFacts;
}
