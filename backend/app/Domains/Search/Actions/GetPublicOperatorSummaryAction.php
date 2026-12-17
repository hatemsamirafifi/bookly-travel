<?php

namespace App\Domains\Search\Actions;

use App\Domains\Reviews\Models\Review;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Collection;

class GetPublicOperatorSummaryAction
{
    public function execute(Tour $tour): ?array
    {
        $partner = $tour->partnerRecord;
        if (! $partner || ! $partner->isPubliclyEligible()) {
            return null;
        }

        $profile = $partner->profile;
        $publicName = is_string($profile?->company_name) ? trim($profile->company_name) : '';
        if (! $profile || $publicName === '') {
            return null;
        }

        $reviewStats = Review::query()
            ->whereIn('tour_id', Tour::published()->select('id')
                ->where('partner_id', $partner->id)->where('availability_enabled', true))
            ->whereIn('status', ['visible', 'flagged'])
            ->selectRaw('tour_id, COUNT(*) as visible_review_count, SUM(rating) as visible_rating_sum')
            ->groupBy('tour_id');

        // Approximate scope is only a candidate prefilter. Final eligibility
        // uses the exact shared Tour::isPubliclyBookable() invariant (which
        // includes today) against eager-loaded availability collections, so
        // expired/fully-blocked/unpriced/unpublished tours never count and no
        // per-tour N+1 query is issued.
        $candidates = Tour::bookable()
            ->where('partner_id', $partner->id)
            ->leftJoinSub($reviewStats, 'public_reviews', 'public_reviews.tour_id', '=', 'tours.id')
            ->select('tours.*', 'public_reviews.visible_review_count', 'public_reviews.visible_rating_sum')
            ->with(['availabilityRules', 'availabilityExceptions'])
            ->withExists([
                'scheduleDepartureProjection as has_materialized_schedule',
                'options as has_configured_options',
            ])
            ->get();

        $candidates->where('has_materialized_schedule', true)->load('scheduleDepartureProjection');
        $candidates->where('has_configured_options', true)->load('options');

        $eligibleTours = $candidates
            ->filter(function (Tour $candidate) use ($partner): bool {
                // The SQL scope already checks fresh owner eligibility. Every
                // candidate belongs to this known owner; reuse its loaded facts
                // instead of querying that same partner again for every tour.
                $candidate->setRelation('partnerRecord', $partner);
                if (! $candidate->relationLoaded('scheduleDepartureProjection')) {
                    $candidate->setRelation('scheduleDepartureProjection', new Collection);
                }
                if (! $candidate->relationLoaded('options')) {
                    $candidate->setRelation('options', new Collection);
                }

                return $candidate->isPubliclyBookable();
            });

        // Add review counts and rating totals only for exactly eligible tours.
        $reviewCount = (int) $eligibleTours->sum('visible_review_count');
        $ratingSum = (int) $eligibleTours->sum('visible_rating_sum');

        return [
            'name' => $publicName,
            'description' => $profile->business_description,
            'logo_url' => $profile->logo_url,
            'verified' => true,
            'tour_count' => $eligibleTours->count(),
            'review_count' => $reviewCount,
            'average_rating' => $reviewCount > 0
                ? round($ratingSum / $reviewCount, 2)
                : null,
        ];
    }
}
