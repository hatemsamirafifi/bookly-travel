<?php

use App\Domains\Booking\Controllers\BookingMessagingController;
use App\Domains\Booking\Controllers\Partner\PartnerBookingController;
use App\Domains\Booking\Controllers\Partner\PartnerBookingSupportController;
use App\Domains\Partner\Controllers\ActionCenterController;
use App\Domains\Partner\Controllers\AnalyticsController;
use App\Domains\Partner\Controllers\AvailabilityController;
use App\Domains\Partner\Controllers\BookingController;
use App\Domains\Partner\Controllers\NotificationController;
use App\Domains\Partner\Controllers\OnboardingStatusController;
use App\Domains\Partner\Controllers\PartnerHugeRteMediaController;
use App\Domains\Partner\Controllers\PartnerStripeConnectController;
use App\Domains\Partner\Controllers\PartnerTeamAuditController;
use App\Domains\Partner\Controllers\PartnerTeamInvitationController;
use App\Domains\Partner\Controllers\PartnerTeamMemberController;
use App\Domains\Partner\Controllers\PricingController;
use App\Domains\Partner\Controllers\ProfileController;
use App\Domains\Partner\Controllers\ReviewController;
use App\Domains\Partner\Controllers\TourController;
use App\Domains\Partner\Controllers\TourDepartureController;
use App\Domains\Partner\Controllers\TourRevisionController;
use App\Domains\Partner\Controllers\UploadController;
use App\Domains\Payment\Controllers\Partner\FinancialSummaryController;
use App\Domains\Payment\Controllers\Partner\PartnerCommissionTermsController;
use App\Domains\Payment\Controllers\Partner\PartnerFinanceBookingsController;
use App\Domains\Payment\Controllers\Partner\PartnerFinanceController;
use App\Domains\Payment\Controllers\Partner\PartnerFinanceEarningsController;
use App\Domains\Payment\Controllers\Partner\PartnerSettlementsController;
use App\Domains\Payment\Controllers\Partner\PartnerSettlementStatementsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Partner API Routes
|--------------------------------------------------------------------------
| Routes for authenticated partner users.
| Prefix: /api/partner
*/

Route::middleware(['auth:sanctum', 'partner'])->group(function () {

    // Uploads (signed URLs for R2 direct upload)
    Route::prefix('uploads')->group(function () {
        Route::post('signed-url', [UploadController::class, 'signedUrl'])
            ->middleware('throttle:booking.create');
    });

    // HugeRTE Media Library integration for Partners (scoped strictly to partner's owned tour media)
    Route::get('hugerte/media', PartnerHugeRteMediaController::class)
        ->name('partner.hugerte.media')
        ->middleware('throttle:booking.get');

    // Tours
    Route::prefix('tours')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [TourController::class, 'index']);
        Route::post('/', [TourController::class, 'store']);
        Route::post('schedule-preview', [AvailabilityController::class, 'previewDraft']);

        // EGM-005 D1 Server-Authoritative Draft Management & Recovery
        Route::get('drafts', [TourController::class, 'listDrafts']);
        Route::get('drafts/latest', [TourController::class, 'latestGeneralDraft']);
        Route::post('drafts', [TourController::class, 'saveGeneralDraft']);
        Route::get('drafts/{draftId}', [TourController::class, 'showDraft']);
        Route::put('drafts/{draftId}', [TourController::class, 'updateDraft']);
        Route::post('drafts/{draftId}/resume', [TourController::class, 'resumeDraft']);
        Route::delete('drafts/{draftId}', [TourController::class, 'discardDraft']);

        Route::get('{id}', [TourController::class, 'show']);
        Route::put('{id}', [TourController::class, 'update']);
        Route::delete('{id}', [TourController::class, 'destroy']);
        Route::post('{id}/drafts/save', [TourController::class, 'saveDraft']);
        Route::get('{id}/drafts/latest', [TourController::class, 'latestDraft']);
        Route::post('{id}/submit', [TourController::class, 'submitForReview']);
        Route::post('{id}/archive', [TourController::class, 'archive']);

        // EGM-003 owned content revisions (Partner Content API contract §3)
        Route::get('{id}/revisions', [TourRevisionController::class, 'index']);
        Route::post('{id}/revisions', [TourRevisionController::class, 'store']);
        Route::get('{id}/revisions/{revisionId}', [TourRevisionController::class, 'show']);
        Route::put('{id}/revisions/{revisionId}', [TourRevisionController::class, 'update']);
        Route::post('{id}/revisions/{revisionId}/submit', [TourRevisionController::class, 'submit']);
        Route::post('{id}/revisions/{revisionId}/withdraw', [TourRevisionController::class, 'withdraw']);
        Route::get('{id}/revision-requests', [TourRevisionController::class, 'requests']);
        Route::post('{id}/revision-requests/{requestId}/respond', [TourRevisionController::class, 'respond']);

        // Pricing and Availability CRUD
        Route::prefix('{tourId}')->group(function () {
            // Pricing Resource
            Route::get('pricing', [PricingController::class, 'index']);
            Route::post('pricing/sync', [PricingController::class, 'sync']);
            Route::post('pricing', [PricingController::class, 'store']);
            Route::put('pricing/{tierId}', [PricingController::class, 'update']);
            Route::delete('pricing/{tierId}', [PricingController::class, 'destroy']);

            // Availability Resource
            Route::get('availability', [AvailabilityController::class, 'index']);
            Route::put('availability', [AvailabilityController::class, 'update']);
            Route::post('availability/schedule-preview', [AvailabilityController::class, 'preview']);
            Route::post('availability/rules', [AvailabilityController::class, 'storeRule']);
            Route::put('availability/rules/{ruleId}', [AvailabilityController::class, 'updateRule']);
            Route::delete('availability/rules/{ruleId}', [AvailabilityController::class, 'destroyRule']);
            Route::post('availability/exceptions', [AvailabilityController::class, 'storeException']);
            Route::put('availability/exceptions/{exceptionId}', [AvailabilityController::class, 'updateException']);
            Route::delete('availability/exceptions/{exceptionId}', [AvailabilityController::class, 'destroyException']);

            // Explicit Departures Resource (EGM-005 D3, D4)
            Route::get('departures', [TourDepartureController::class, 'index']);
            Route::post('departures', [TourDepartureController::class, 'store']);
            Route::post('departures/generate', [TourDepartureController::class, 'generate']);
            Route::put('departures/{departureId}', [TourDepartureController::class, 'update']);
            Route::post('departures/{departureId}/cancel', [TourDepartureController::class, 'cancel']);
        });
    });

    Route::get('action-center', ActionCenterController::class)
        ->name('partner.action-center')
        ->middleware('throttle:booking.get');

    Route::name('partner.booking-messages.')->group(function () {
        Route::get('booking-messages', [BookingMessagingController::class, 'inbox'])->name('inbox')->middleware('throttle:booking.get');
        Route::get('bookings/{reference}/messages', [BookingMessagingController::class, 'show'])->name('show')->middleware('throttle:booking.get');
        Route::post('bookings/{reference}/messages', [BookingMessagingController::class, 'send'])->name('send')->middleware('throttle:booking.message.write');
        Route::post('bookings/{reference}/messages/read', [BookingMessagingController::class, 'read'])->name('read')->middleware('throttle:booking.get');
        Route::post('bookings/{reference}/messages/{messageId}/report', [BookingMessagingController::class, 'report'])
            ->whereNumber('messageId')->name('report')->middleware('throttle:booking.message.report');
    });

    // Bookings (existing routes preserved)
    Route::prefix('bookings')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [PartnerBookingController::class, 'index'])->name('partner.bookings.index');
        Route::get('{reference}', [PartnerBookingController::class, 'show'])->name('partner.bookings.show');
        Route::patch('{reference}/status', [PartnerBookingController::class, 'updateStatus']);
        Route::post('{reference}/cancellation-request', [BookingController::class, 'requestCancellation']);
    });

    // Reviews
    Route::prefix('reviews')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [ReviewController::class, 'index']);
        Route::post('{id}/responses', [ReviewController::class, 'storeResponse']);
        Route::put('{id}/responses', [ReviewController::class, 'updateResponse']);
    });

    // Analytics
    Route::prefix('analytics')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [AnalyticsController::class, 'index']);
    });

    // Profile & Settings
    Route::prefix('profile')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update']);
    });

    Route::prefix('settings')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [ProfileController::class, 'settings']);
        Route::put('/', [ProfileController::class, 'updateSettings']);
    });

    // Onboarding Status
    Route::get('onboarding-status', [OnboardingStatusController::class, 'show'])
        ->middleware('throttle:booking.get');
    Route::get('onboarding/status', [OnboardingStatusController::class, 'show'])
        ->middleware('throttle:booking.get');
    Route::post('onboarding/resubmit', [OnboardingStatusController::class, 'resubmit'])
        ->middleware('throttle:booking.create');

    // Notifications
    Route::prefix('notifications')->middleware('throttle:booking.get')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('read-all', [NotificationController::class, 'markAllAsRead']);
    });

    // Financial summary (existing route preserved)
    Route::get('financial-summary', [FinancialSummaryController::class, 'index'])
        ->middleware('throttle:booking.get');

    // B6 strict supplier finance projections (read-only, separate from legacy summary)
    Route::get('finance/summary', [PartnerFinanceController::class, 'summary'])
        ->name('partner.finance.summary')
        ->middleware('throttle:booking.get');
    Route::get('finance/connect-readiness', [PartnerFinanceController::class, 'connectReadiness'])
        ->name('partner.finance.connect-readiness')
        ->middleware('throttle:booking.get');
    Route::get('bookings/{reference}/finance', [PartnerFinanceController::class, 'booking'])
        ->name('partner.bookings.finance')
        ->middleware('throttle:booking.get');

    // Phase F partner finance APIs (F-T07: F1-F4 + E1 OC-E1-02d zero-PII booking index)
    Route::get('finance/bookings', [PartnerFinanceBookingsController::class, 'index'])
        ->name('partner.finance.bookings.index')
        ->middleware('throttle:booking.get');
    Route::get('finance/earnings', [PartnerFinanceEarningsController::class, 'index'])
        ->name('partner.finance.earnings.index')
        ->middleware('throttle:booking.get');
    Route::get('finance/commission-terms', [PartnerCommissionTermsController::class, 'show'])
        ->name('partner.finance.commission-terms.show')
        ->middleware('throttle:booking.get');
    Route::get('finance/settlements/transfers', [PartnerSettlementsController::class, 'transfers'])
        ->name('partner.finance.settlements.transfers')
        ->middleware('throttle:booking.get');
    Route::get('finance/settlements/payouts', [PartnerSettlementsController::class, 'payouts'])
        ->name('partner.finance.settlements.payouts')
        ->middleware('throttle:booking.get');
    Route::get('finance/settlements/disputes', [PartnerSettlementsController::class, 'disputes'])
        ->name('partner.finance.settlements.disputes')
        ->middleware('throttle:booking.get');
    Route::get('finance/statements', [PartnerSettlementStatementsController::class, 'index'])
        ->name('partner.finance.statements.index')
        ->middleware('throttle:booking.get');
    Route::get('finance/statements/{statementNumber}', [PartnerSettlementStatementsController::class, 'show'])
        ->name('partner.finance.statements.show')
        ->middleware('throttle:booking.get');
    Route::get('finance/statements/{statementNumber}/download', [PartnerSettlementStatementsController::class, 'download'])
        ->name('partner.finance.statements.download')
        ->middleware('throttle:booking.get');

    // Stripe Connect Payouts & Onboarding
    Route::prefix('stripe')->group(function () {
        Route::get('status', [PartnerStripeConnectController::class, 'status'])
            ->middleware('throttle:booking.get');
        Route::post('onboard', [PartnerStripeConnectController::class, 'onboard'])
            ->middleware('throttle:booking.create');
        Route::get('dashboard', [PartnerStripeConnectController::class, 'dashboard'])
            ->middleware('throttle:booking.get');
    });

    // B6 booking support requests
    Route::get('bookings/{reference}/support-requests', [PartnerBookingSupportController::class, 'index'])
        ->name('partner.bookings.support-requests.index')
        ->middleware('throttle:booking.get');
    Route::post('bookings/{reference}/support-requests', [PartnerBookingSupportController::class, 'store'])
        ->name('partner.bookings.support-requests.store')
        ->middleware('throttle:booking.support.create');
    Route::get('bookings/{reference}/support-requests/{caseReference}', [PartnerBookingSupportController::class, 'show'])
        ->name('partner.bookings.support-requests.show')
        ->middleware('throttle:booking.get');

    // E1 partner team management (Owner-only except self-removal on DELETE member)
    Route::prefix('team')->group(function () {
        Route::get('members', [PartnerTeamMemberController::class, 'index'])
            ->name('partner.team.members.index')
            ->middleware('throttle:booking.get');
        Route::patch('members/{membershipId}/role', [PartnerTeamMemberController::class, 'updateRole'])
            ->whereNumber('membershipId')
            ->name('partner.team.members.update-role')
            ->middleware('throttle:booking.create');
        Route::post('members/{membershipId}/suspend', [PartnerTeamMemberController::class, 'suspend'])
            ->whereNumber('membershipId')
            ->name('partner.team.members.suspend')
            ->middleware('throttle:booking.create');
        Route::post('members/{membershipId}/reactivate', [PartnerTeamMemberController::class, 'reactivate'])
            ->whereNumber('membershipId')
            ->name('partner.team.members.reactivate')
            ->middleware('throttle:booking.create');
        Route::delete('members/{membershipId}', [PartnerTeamMemberController::class, 'destroy'])
            ->whereNumber('membershipId')
            ->name('partner.team.members.destroy')
            ->middleware('throttle:booking.create');

        Route::get('invitations', [PartnerTeamInvitationController::class, 'index'])
            ->name('partner.team.invitations.index')
            ->middleware('throttle:booking.get');
        Route::post('invitations', [PartnerTeamInvitationController::class, 'store'])
            ->name('partner.team.invitations.store')
            ->middleware('throttle:partner.team.invite');
        Route::post('invitations/{invitationId}/resend', [PartnerTeamInvitationController::class, 'resend'])
            ->whereNumber('invitationId')
            ->name('partner.team.invitations.resend')
            ->middleware('throttle:partner.team.invite');
        Route::delete('invitations/{invitationId}', [PartnerTeamInvitationController::class, 'destroy'])
            ->whereNumber('invitationId')
            ->name('partner.team.invitations.destroy')
            ->middleware('throttle:partner.team.invite');

        Route::get('audit', [PartnerTeamAuditController::class, 'index'])
            ->name('partner.team.audit')
            ->middleware('throttle:booking.get');
    });

});

// OC-E1-01 mode (b): authenticated existing-user invitation acceptance sits
// outside `partner` middleware so ineligible roles receive 409 TEAM_CANDIDATE_INELIGIBLE.
Route::post('team/invitation-accept', [PartnerTeamInvitationController::class, 'acceptAuthenticated'])
    ->name('partner.team.invitation-accept')
    ->middleware(['auth:sanctum', 'throttle:booking.create']);
