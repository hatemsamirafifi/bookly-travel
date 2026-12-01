<?php

namespace App\Domains\Partner\Jobs;

use App\Domains\Partner\Services\TourDepartureService;
use App\Models\Tour;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Materialize offered dates for the rolling schedule horizon.
 */
class MaintainDepartureHorizonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function handle(TourDepartureService $departureService): void
    {
        $startDate = now('UTC')->startOfDay();
        $endDate = $startDate->copy()->addDays(TourDepartureService::MAX_HORIZON_DAYS);
        Tour::query()
            ->where('status', 'published')
            ->where('availability_enabled', true)
            ->whereHas('availabilityRules', fn ($rules) => $rules->whereNotNull('timezone'))
            ->with(['partnerRecord'])
            ->chunkById(50, function ($tours) use ($departureService, $startDate, $endDate): void {
                /** @var Tour $tour */
                foreach ($tours as $tour) {
                    if (! $tour->hasEligiblePublicOwner()) {
                        continue;
                    }

                    try {
                        $departureService->generateForTour($tour, $startDate, $endDate);
                    } catch (\Throwable $exception) {
                        Log::warning('Failed to maintain departure horizon for tour', [
                            'tour_id' => $tour->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });
    }
}
