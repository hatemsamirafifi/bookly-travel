<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Payment\Services\StripeDisputeState;
use Stripe\Event;

class HandleDisputeClosed
{
    public function __construct(
        private readonly StripeDisputeState $disputes,
    ) {}

    public function execute(Event $event, string $eventId): array
    {
        $outcome = data_get($event, 'data.object.status');
        if ($outcome === 'won' || $outcome === 'lost') {
            $this->disputes->record($event, $eventId, $outcome);
        }

        return [];
    }
}
