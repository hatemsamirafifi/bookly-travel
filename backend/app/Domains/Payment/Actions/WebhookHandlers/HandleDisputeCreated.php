<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Payment\Services\StripeDisputeState;
use Stripe\Event;

class HandleDisputeCreated
{
    public function __construct(
        private readonly StripeDisputeState $disputes,
    ) {}

    public function execute(Event $event, string $eventId): array
    {
        $this->disputes->record($event, $eventId, 'open');

        return [];
    }
}
