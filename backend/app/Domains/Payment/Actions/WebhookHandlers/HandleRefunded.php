<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Payment\Actions\ProcessRefundAction;
use App\Domains\Payment\DTOs\RefundFacts;

class HandleRefunded
{
    public function __construct(
        private readonly ProcessRefundAction $refunds,
    ) {}

    public function reconcile(RefundFacts $facts): bool
    {
        return $this->refunds->reconcileRefund($facts);
    }
}
