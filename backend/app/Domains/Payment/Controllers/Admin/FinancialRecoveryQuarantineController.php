<?php

namespace App\Domains\Payment\Controllers\Admin;

use App\Domains\Payment\Actions\ReleaseQuarantinedFinancialEventAction;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Http\Controllers\Controller;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialRecoveryQuarantineController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));

        $paginator = StripeWebhookEvent::query()
            ->whereNotNull('quarantined_at')
            ->where('processing_status', StripeWebhookEvent::STATUS_QUARANTINED)
            ->orderByDesc('quarantined_at')
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (StripeWebhookEvent $event): array => $this->serialize($event))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function release(
        Request $request,
        int $event,
        ReleaseQuarantinedFinancialEventAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $released = $action->execute($actor, $event, (string) $validated['reason']);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Not found.'], 404);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'data' => $this->serialize($released),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Expose operational quarantine metadata only — never raw_payload or financial_facts.
     *
     * @return array<string, mixed>
     */
    private function serialize(StripeWebhookEvent $event): array
    {
        return [
            'id' => $event->id,
            'stripe_event_id' => $event->stripe_event_id,
            'event_type' => $event->event_type,
            'processing_status' => $event->processing_status,
            'reconcile_attempts' => $event->reconcile_attempts,
            'unresolved_reason' => $event->unresolved_reason,
            'quarantined_at' => $event->quarantined_at?->toIso8601String(),
            'quarantine_reason' => $event->quarantine_reason,
            'quarantine_class' => $event->quarantine_class,
            'quarantine_released_at' => $event->quarantine_released_at?->toIso8601String(),
            'quarantine_released_by_user_id' => $event->quarantine_released_by_user_id,
            'quarantine_release_count' => $event->quarantine_release_count,
            'created_at' => $event->created_at->toIso8601String(),
        ];
    }
}
