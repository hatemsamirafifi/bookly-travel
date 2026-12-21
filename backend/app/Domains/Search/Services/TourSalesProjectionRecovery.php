<?php

namespace App\Domains\Search\Services;

use App\Domains\Search\Jobs\ReconcileTourSalesProjection;
use App\Models\Tour;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Exceptions\ApiException;
use RuntimeException;
use Throwable;

class TourSalesProjectionRecovery
{
    private const TABLE = 'pending_tour_sales_projections';

    private const RETRY_SECONDS = 90;

    public function __construct(
        private readonly TourPublicCacheService $cache,
        private readonly TourPublicProjectionService $projection,
    ) {}

    public function record(Tour $tour): void
    {
        $tourId = (int) $tour->id;
        $revision = (string) Str::uuid();
        $target = ['id' => $tourId, 'slug' => (string) $tour->slug, 'content_version' => (int) $tour->content_version];

        DB::table(self::TABLE)->upsert([
            'tour_id' => $tourId,
            'revision' => $revision,
            'slug' => $target['slug'],
            'content_version' => $target['content_version'],
            'retry_at' => now(),
        ], ['tour_id'], ['revision', 'slug', 'content_version', 'retry_at']);

        DB::afterCommit(function () use ($tourId, $revision, $target): void {
            try {
                $this->cache->invalidateSalesProjection($target);
            } catch (Throwable $error) {
                Log::warning('tour_projection.sales_cache_invalidation_failed', [
                    'tour_id' => $tourId,
                    'exception' => $error::class,
                ]);
            }

            $this->dispatchDue($tourId, $revision);
        });
    }

    public function recoverPending(): void
    {
        $pending = DB::table(self::TABLE)->where('retry_at', '<=', now())
            ->orderBy('retry_at')->orderBy('tour_id')->limit(100)->get(['tour_id', 'revision']);

        foreach ($pending as $marker) {
            $this->dispatchDue((int) $marker->tour_id, (string) $marker->revision);
        }
    }

    private function dispatchDue(int $tourId, string $revision): void
    {
        try {
            $claimed = DB::table(self::TABLE)->where('tour_id', $tourId)->where('revision', $revision)
                ->where('retry_at', '<=', now())
                ->update(['retry_at' => now()->addSeconds(self::RETRY_SECONDS)]);

            if ($claimed === 1) {
                Bus::dispatch((new ReconcileTourSalesProjection($tourId, $revision))->onQueue(
                    (string) config('scout.sales_projection_queue')
                ));
            }
        } catch (Throwable $error) {
            Log::warning('tour_projection.sales_dispatch_failed', [
                'tour_id' => $tourId,
                'revision' => $revision,
                'exception' => $error::class,
            ]);
        }
    }

    public function reconcile(int $tourId, string $revision): void
    {
        $this->projection->withIndexProjection($tourId, function (?Tour $tour) use ($tourId, $revision): void {
            if ($tour === null) {
                return;
            }

            $pending = DB::table(self::TABLE)->where('tour_id', $tourId)->where('revision', $revision);
            $marker = (clone $pending)->lockForUpdate()->first(['slug', 'content_version']);
            if ($marker === null) {
                return;
            }

            try {
                $this->cache->invalidateSalesProjection([
                    'id' => $tourId,
                    'slug' => (string) $marker->slug,
                    'content_version' => (int) $marker->content_version,
                ]);
            } finally {
                // Search still converges when cache is unavailable. The cache
                // exception leaves the marker pending for another pass.
                $this->updateIndex($tour);
            }

            $pending->delete();
        });
    }

    private function updateIndex(Tour $tour): void
    {
        $searchable = $tour->shouldBeSearchable();
        if (config('scout.driver') !== 'meilisearch') {
            $searchable ? $tour->searchableSync() : $tour->unsearchableSync();

            return;
        }

        $client = new MeilisearchClient(
            (string) config('scout.meilisearch.host'),
            (string) config('scout.meilisearch.key'),
            new HttpClient(['connect_timeout' => 1, 'timeout' => 3]),
        );
        $index = $client->index($tour->indexableAs());
        $key = $tour->getScoutKeyName();
        try {
            if ($searchable) {
                $document = array_merge($tour->toSearchableArray(), $tour->scoutMetadata(), [$key => $tour->getScoutKey()]);
                $task = $index->addDocuments([$document], $key);
            } else {
                $task = $index->deleteDocuments([$tour->getScoutKey()]);
            }
            $result = $client->waitForTask($task['taskUid'], 3000);
        } catch (ApiException $error) {
            if (! $searchable && $error->errorCode === 'index_not_found') {
                return;
            }

            throw $error;
        }

        if ($result['status'] !== 'succeeded' && ($searchable || ($result['error']['code'] ?? null) !== 'index_not_found')) {
            throw new RuntimeException('Meilisearch did not complete the tour sales projection.');
        }
    }
}
