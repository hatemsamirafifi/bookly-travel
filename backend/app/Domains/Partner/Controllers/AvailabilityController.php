<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Partner\Models\AvailabilityRule;
use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Partner\Services\TourService;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AvailabilityController extends Controller
{
    public function __construct(
        private readonly TourService $tourService,
        private readonly TourDepartureService $departures,
    ) {}

    private function getTour(Request $request, int $tourId): Tour
    {
        $tour = $this->tourService->getForPartner($tourId, (int) $request->attributes->get('partner_id'));
        abort_if($tour === null, 404, 'Tour not found or access denied.');

        return $tour;
    }

    public function index(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);

        return response()->json([
            'data' => [
                'availability_enabled' => $tour->acceptsNewBookings(),
                'rules' => $tour->availabilityRules,
                'exceptions' => $tour->availabilityExceptions->whereIn('exception_type', ['block', 'closed', 'price_multiplier'])->values(),
            ],
        ]);
    }

    public function update(Request $request, string $tourId, GovernanceAuditService $audit): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $request->validate(['availability_enabled' => 'required|boolean']);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $enabled = (bool) $validated['availability_enabled'];

        DB::transaction(function () use ($tour, $enabled, $actor, $audit): void {
            $locked = $this->departures->lockOwnedTour($tour);
            $before = $locked->getAttribute('availability_enabled');
            if ($before === $enabled) {
                return;
            }

            $locked->forceFill(['availability_enabled' => $enabled])->save();
            $audit->log(
                $actor, 'tour.availability_updated', $locked,
                ['availability_enabled' => $before], ['availability_enabled' => $enabled],
            );
        });

        return response()->json(['data' => ['availability_enabled' => $enabled]]);
    }

    public function storeRule(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $this->validateRuleInput($request);

        $rule = DB::transaction(function () use ($tour, $validated): AvailabilityRule {
            $locked = $this->departures->lockOwnedTour($tour);
            $rule = new AvailabilityRule($validated);
            $this->validateRuleTime($rule);
            $this->departures->assertRuleHasNoConflicts($locked, $rule);

            $rule = $locked->availabilityRules()->create($validated);
            $locked->touch();

            return $rule;
        });

        return response()->json(['data' => $rule], 201);
    }

    public function preview(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $request->validate(['schedule_mode' => 'required|in:specific,date_range,entire_month,ongoing']);

        if ($request->input('schedule_mode') === 'specific') {
            $validated = $request->validate([
                'tour_option_id' => 'nullable|integer|min:1',
                'local_date' => 'required|date_format:Y-m-d',
                'local_time' => ['required', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/'],
                'timezone' => 'required|string|timezone:all',
                'capacity' => 'prohibited',
                'booking_cutoff_hours' => 'sometimes|nullable|integer|min:0|max:8760',
                'calendar_days' => 'sometimes|nullable|integer|between:1,365',
            ]);

            return response()->json($this->departures->previewManualDate($tour, $validated));
        }

        $rule = new AvailabilityRule($this->validateRuleInput($request));
        $this->validateRuleTime($rule);

        return response()->json($this->departures->previewRule($tour, $rule));
    }

    public function previewDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tour_id' => 'nullable|integer|min:1',
            'start_date' => 'nullable|date_format:Y-m-d',
            'availability_rules' => 'present|array',
            'availability_rules.*.rule_type' => 'required|in:recurring,specific_date',
            'availability_rules.*.start_date' => 'required|date_format:Y-m-d',
            'availability_rules.*.end_date' => 'nullable|date_format:Y-m-d|after_or_equal:availability_rules.*.start_date',
            'availability_rules.*.start_time' => 'required|date_format:H:i',
            'availability_rules.*.timezone' => 'required|timezone:all',
            'availability_rules.*.days_of_week' => 'nullable|array',
            'availability_rules.*.days_of_week.*' => 'integer|between:0,6',
            'availability_rules.*.calendar_days' => 'nullable|integer|between:1,365',
            'availability_rules.*.capacity' => 'prohibited',
            'availability_exceptions' => 'nullable|array',
            'availability_exceptions.*.exception_type' => 'required|in:block,closed,blackout,price_multiplier,specific',
            'availability_exceptions.*.date' => 'required|date_format:Y-m-d',
            'availability_exceptions.*.start_time' => 'nullable|date_format:H:i',
            'availability_exceptions.*.capacity' => 'prohibited',
            'options' => 'nullable|array',
            'options.*.id' => 'nullable|integer|min:1|distinct',
            'options.*.title' => 'required|string|max:255',
            'options.*.start_time' => 'nullable|date_format:H:i',
            'options.*.weekdays' => 'nullable|array',
            'options.*.weekdays.*' => 'in:0,1,2,3,4,5,6,mon,tue,wed,thu,fri,sat,sun',
            'options.*.days_of_week' => 'nullable|array',
            'options.*.days_of_week.*' => 'integer|between:0,6',
            'options.*.capacity' => 'prohibited',
        ]);
        $tour = isset($validated['tour_id']) ? $this->getTour($request, (int) $validated['tour_id']) : new Tour;
        foreach ($validated['availability_rules'] as $attributes) {
            $this->validateRuleTime(new AvailabilityRule($attributes));
        }

        return response()->json($this->departures->previewDraft($tour, $validated));
    }

    private function validateRuleInput(Request $request): array
    {
        $validated = $request->validate([
            'schedule_mode' => 'required_without:rule_type|in:date_range,entire_month,ongoing',
            'rule_type' => 'required_without:schedule_mode|in:recurring,specific_date',
            'days_of_week' => 'nullable|array',
            'days_of_week.*' => 'integer|between:0,6',
            'start_time' => 'required|date_format:H:i',
            'start_date' => 'required_unless:schedule_mode,entire_month|date_format:Y-m-d',
            'end_date' => 'nullable|required_if:schedule_mode,date_range|date_format:Y-m-d|after_or_equal:start_date',
            'month' => 'required_if:schedule_mode,entire_month|date_format:Y-m',
            'timezone' => 'required|timezone:all',
            'calendar_days' => 'nullable|integer|between:1,365',
            'capacity' => 'prohibited',
        ]);

        $mode = $validated['schedule_mode'] ?? null;
        if ($mode === 'entire_month') {
            $month = Carbon::parse($validated['month'] . '-01', 'UTC');
            $validated['start_date'] = $month->toDateString();
            $validated['end_date'] = $month->endOfMonth()->toDateString();
        }
        if ($mode === 'ongoing') {
            $validated['end_date'] = null;
        }
        $validated['rule_type'] ??= 'recurring';
        unset($validated['schedule_mode'], $validated['month']);

        return $validated;
    }

    public function updateRule(Request $request, string $tourId, string $ruleId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $request->validate([
            'rule_type' => 'sometimes|required|in:recurring,specific_date',
            'days_of_week' => 'nullable|array',
            'days_of_week.*' => 'integer|between:0,6',
            'start_time' => 'sometimes|required|date_format:H:i',
            'start_date' => 'sometimes|required|date_format:Y-m-d',
            'end_date' => 'sometimes|nullable|date_format:Y-m-d',
            'timezone' => 'sometimes|required|timezone:all',
            'calendar_days' => 'sometimes|nullable|integer|between:1,365',
            'confirm_booked_withdrawal' => 'sometimes|boolean',
            'capacity' => 'prohibited',
        ]);
        $confirmed = (bool) ($validated['confirm_booked_withdrawal'] ?? false);
        unset($validated['confirm_booked_withdrawal']);

        $rule = DB::transaction(function () use ($tour, $ruleId, $validated, $confirmed): AvailabilityRule {
            $locked = $this->departures->lockOwnedTour($tour);
            $rule = $locked->availabilityRules()->findOrFail((int) $ruleId);
            $rule->fill($validated);
            $start = $rule->start_date?->toDateString();
            $end = $rule->end_date?->toDateString();
            if ($start !== null && $end !== null && $end < $start) {
                throw ValidationException::withMessages(['end_date' => ['The end date must be on or after the start date.']]);
            }

            if ($rule->isDirty()) {
                $this->validateRuleTime($rule);
                $this->departures->assertRuleHasNoConflicts($locked, $rule);
                $rule->save();
                $this->withdrawRuleDepartures($locked, $rule, $confirmed);
                $locked->touch();
            }

            return $rule;
        });

        return response()->json(['data' => $rule]);
    }

    private function validateRuleTime(AvailabilityRule $rule): void
    {
        $start = $rule->start_date;
        $time = $rule->getAttributes()['start_time'] ?? null;
        if ($start === null || ! is_string($time) || $rule->timezone === null) {
            return;
        }

        $days = $rule->days_of_week ?? [];
        if ($rule->rule_type === 'recurring' && $days !== []
            && ! in_array($start->dayOfWeek, $days, false)
            && ! in_array(strtolower($start->format('D')), $days, true)) {
            return;
        }

        $this->departures->resolveStartsAtInTimezone($start->toDateString(), $time, $rule->timezone);
    }

    public function destroyRule(Request $request, string $tourId, string $ruleId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $request->validate(['confirm_booked_withdrawal' => 'sometimes|boolean']);

        DB::transaction(function () use ($tour, $ruleId, $validated): void {
            $locked = $this->departures->lockOwnedTour($tour);
            $rule = $locked->availabilityRules()->findOrFail((int) $ruleId);
            $rule->update(['retired_at' => now()]);
            $this->withdrawRuleDepartures($locked, $rule, (bool) ($validated['confirm_booked_withdrawal'] ?? false));
            $locked->touch();
        });

        return response()->json(['message' => 'Availability rule withdrawn.']);
    }

    private function withdrawRuleDepartures(Tour $tour, AvailabilityRule $rule, bool $confirmed): void
    {
        $tour->load(['availabilityRules', 'availabilityExceptions']);

        $tour->departures()->active()->where('recurrence_rule_id', $rule->id)
            ->where('starts_at', '>', now())
            ->with('tourOption')
            ->eachById(function (TourDeparture $departure) use ($tour, $confirmed, $rule): void {
                if ($this->departures->matchingRecurrenceRule($tour, $departure, (int) $rule->id) !== null) {
                    return;
                }

                $replacement = $this->departures->matchingRecurrenceRule($tour, $departure);
                if ($replacement !== null) {
                    $departure->update(['recurrence_rule_id' => $replacement->id]);

                    return;
                }

                $this->departures->cancelDeparture($departure, $confirmed, $tour, refreshProjection: false);
            });
    }

    public function storeException(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $request->validate([
            'exception_type' => 'required|in:block,price_multiplier',
            'date' => 'required|date_format:Y-m-d',
            'start_time' => 'nullable|date_format:H:i',
            'capacity' => 'prohibited',
            'price_multiplier' => 'nullable|required_if:exception_type,price_multiplier|numeric|min:0',
            'note' => 'nullable|string|max:255',
        ]);

        $exception = DB::transaction(function () use ($tour, $validated) {
            $locked = $this->departures->lockOwnedTour($tour);
            $exception = $locked->availabilityExceptions()->create($validated);
            $locked->touch();

            return $exception;
        });

        return response()->json(['data' => $exception], 201);
    }

    public function updateException(Request $request, string $tourId, string $exceptionId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);
        $validated = $request->validate([
            'exception_type' => 'sometimes|required|in:block,price_multiplier',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'start_time' => 'nullable|date_format:H:i',
            'capacity' => 'prohibited',
            'price_multiplier' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:255',
        ]);

        $exception = DB::transaction(function () use ($tour, $exceptionId, $validated) {
            $locked = $this->departures->lockOwnedTour($tour);
            $exception = $locked->availabilityExceptions()
                ->whereIn('exception_type', ['block', 'closed', 'price_multiplier'])
                ->findOrFail((int) $exceptionId);
            $exception->update($validated);
            $locked->touch();

            return $exception;
        });

        return response()->json(['data' => $exception]);
    }

    public function destroyException(Request $request, string $tourId, string $exceptionId): JsonResponse
    {
        $tour = $this->getTour($request, (int) $tourId);

        DB::transaction(function () use ($tour, $exceptionId): void {
            $locked = $this->departures->lockOwnedTour($tour);
            $locked->availabilityExceptions()->whereIn('exception_type', ['block', 'closed', 'price_multiplier'])
                ->findOrFail((int) $exceptionId)->delete();
            $locked->touch();
        });

        return response()->json(['message' => 'Availability exception deleted successfully.']);
    }
}
