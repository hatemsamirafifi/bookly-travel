<?php

namespace App\Domains\Search\Jobs;

use App\Domains\Search\Services\TourSalesProjectionRecovery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileTourSalesProjection implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $tourId,
        public readonly string $revision,
    ) {}

    public function handle(TourSalesProjectionRecovery $recovery): void
    {
        $recovery->reconcile($this->tourId, $this->revision);
    }
}
