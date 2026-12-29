<?php

namespace App\Providers;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Models\StaticPage;
use App\Domains\Admin\Policies\AuthAuditLogPolicy;
use App\Domains\Admin\Policies\BookingPolicy;
use App\Domains\Admin\Policies\BookingSupportRequestPolicy;
use App\Domains\Admin\Policies\CategoryPolicy;
use App\Domains\Admin\Policies\ContentRevisionPolicy;
use App\Domains\Admin\Policies\GovernanceAuditPolicy;
use App\Domains\Admin\Policies\PartnerPolicy;
use App\Domains\Admin\Policies\StaticPagePolicy;
use App\Domains\Admin\Policies\TourPolicy;
use App\Domains\Blog\Models\AuthorProfile;
use App\Domains\Blog\Models\BlogCategory;
use App\Domains\Blog\Models\BlogPost;
use App\Domains\Blog\Models\BlogTag;
use App\Domains\Blog\Policies\BlogCategoryPolicy;
use App\Domains\Blog\Policies\BlogPostPolicy;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\CMS\Models\ContentRevision;
use App\Domains\Media\Models\MediaAsset;
use App\Domains\Media\Models\MediaFolder;
use App\Domains\Media\Models\MediaTag;
use App\Domains\Media\Policies\MediaAssetPolicy;
use App\Domains\Partner\Contracts\TourContentTranslator;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerInvitation;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Services\GeminiTourTranslator;
use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\DeterministicPaymentGateway;
use App\Domains\Payment\Services\PaymentConfigurationGuard;
use App\Domains\Payment\Services\StripeService;
use App\Domains\Reviews\Models\Review;
use App\Domains\Translation\Contracts\ContentTranslatorContract;
use App\Domains\Translation\Services\GeminiContentTranslator;
use App\Models\AuthAuditLog;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use App\Policies\ReviewPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(TourContentTranslator::class, GeminiTourTranslator::class);

        // Admin 2.0 Phase H: field-level content translation engine
        $this->app->bind(ContentTranslatorContract::class, GeminiContentTranslator::class);

        $resolvePaymentGateway = function ($app): StripeService|DeterministicPaymentGateway {
            $gateway = config('services.payment.gateway', 'stripe');

            if ($gateway === 'deterministic') {
                if (! $app->environment(['local', 'testing'])) {
                    throw new \LogicException('The deterministic payment gateway cannot run outside local/testing.');
                }

                return $app->make(DeterministicPaymentGateway::class);
            }

            if ($gateway !== 'stripe') {
                throw new \LogicException("Unsupported payment gateway [{$gateway}].");
            }

            // Fail closed: staging/production must not resolve the Stripe
            // gateway with a missing or mode-mismatched configuration
            // (local/testing return early inside the guard).
            $app->make(PaymentConfigurationGuard::class)->assertValid();

            return $app->make(StripeService::class);
        };
        $this->app->singleton(PaymentGateway::class, $resolvePaymentGateway);
        $this->app->singleton(PaymentRecoveryGateway::class, $resolvePaymentGateway);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fail-closed payment configuration for staging/production: validated
        // once per boot so a misconfigured deploy fails loudly at startup
        // instead of mid-payment. Composer/discovery and build-only artisan
        // commands run before secrets may exist, so they are exempted.
        if ($this->app->environment(['staging', 'production']) && ! $this->runningBuildOnlyConsoleCommand()) {
            $this->app->make(PaymentConfigurationGuard::class)->assertValid();
        }

        // Register policies
        Gate::policy(Review::class, ReviewPolicy::class);
        Gate::policy(Tour::class, TourPolicy::class);
        Gate::policy(Partner::class, PartnerPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(BookingSupportRequest::class, BookingSupportRequestPolicy::class);
        Gate::policy(GovernanceAuditLog::class, GovernanceAuditPolicy::class);
        Gate::policy(AuthAuditLog::class, AuthAuditLogPolicy::class);
        Gate::policy(StaticPage::class, StaticPagePolicy::class);
        Gate::policy(ContentRevision::class, ContentRevisionPolicy::class);
        Gate::policy(BlogPost::class, BlogPostPolicy::class);
        Gate::policy(BlogCategory::class, BlogCategoryPolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(MediaAsset::class, MediaAssetPolicy::class);

        // Spec 013 governance morph maps: GovernanceAuditLog stores actor/target
        // types as these aliases (data-model.md §1/§7). `setting` is a plain
        // target_type string with a null target_id (settings are not Eloquent
        // models), so it has no morph-map entry. StaticPage is added in US9.
        Relation::morphMap([
            'admin' => User::class,
            'tour' => Tour::class,
            'partner' => Partner::class,
            'booking' => Booking::class,
            'review' => Review::class,
            'static_page' => StaticPage::class,
            'invitation' => PartnerInvitation::class,
            'membership' => PartnerMembership::class,
            'member_invitation' => PartnerMemberInvitation::class,
            'blog_post' => BlogPost::class,
            'blog_category' => BlogCategory::class,
            'media_asset' => MediaAsset::class,
            'media_folder' => MediaFolder::class,
            'media_tag' => MediaTag::class,
            'booking_message_report' => BookingMessageReport::class,
            'booking_support_request' => BookingSupportRequest::class,
            'content_revision' => ContentRevision::class,
            'blog_tag' => BlogTag::class,
            'author_profile' => AuthorProfile::class,
            'stripe_webhook_event' => StripeWebhookEvent::class,
            'commission_rule' => CommissionRule::class,
            'financial_adjustment' => FinancialAdjustment::class,
            'partner_performance_tier' => PartnerPerformanceTier::class,
            'booking_commission_snapshot' => BookingCommissionSnapshot::class,
            'supplier_earning_ledger_entry' => SupplierEarningLedgerEntry::class,
            'stripe_settlement_object' => StripeSettlementObject::class,
            'financial_reconciliation_exception' => FinancialReconciliationException::class,
            'settlement_statement' => SettlementStatement::class,
            'settlement_statement_line' => SettlementStatementLine::class,
        ]);

        // Register rate limiters so they are available during testing
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth', function (Request $request) {
            // 10/min/IP is the production brute-force budget (FR-014). Local
            // and browser test environments raise it so the E2E suite's few
            // intentional per-test logins (auth-guards, auth-navigation)
            // cannot trip the shared-IP limiter mid-run; production,
            // staging, and unit tests keep the strict limit unchanged.
            // Browser stack is strictly limited to local or testing with explicit opt-in.
            $isBrowserStack = app()->environment('local')
                || (app()->environment('testing') && (bool) config('app.allow_admin_e2e_fixtures'));
            $limit = $isBrowserStack
                ? max(60, (int) config('app.browser_test_read_rate_limit'))
                : 10;

            return Limit::perMinute($limit)->by($request->ip());
        });

        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        RateLimiter::for('detail', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('listing', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('homepage', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('sitemap', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('reviews', function (Request $request) {
            return Limit::perHour(10)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('booking.create', function (Request $request) {
            // 10/min per authenticated user (IP fallback). The custom 429
            // response emits the spec-007 contract body (booking-api.md:116-125)
            // — `{message, retry_after}` + X-RateLimit-* + Retry-After — instead
            // of Laravel's default `{"message":"Too Many Requests"}`. The
            // callback receives the throttle headers (incl. Retry-After) so the
            // JSON `retry_after` mirrors the header. No locale context exists
            // here (rate limiting runs before the controller validates the body
            // `locale`), so the contract's English message is emitted verbatim.
            return Limit::perMinute(10)
                ->by($request->user()?->id ?: $request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'Too many booking attempts. Please wait and try again.',
                    'retry_after' => $headers['Retry-After'] ?? 0,
                ], 429)->withHeaders($headers));
        });

        RateLimiter::for('booking.message.write', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('booking.message.report', fn (Request $request) => Limit::perHour(5)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('booking.support.create', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('partner.team.invite', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('booking.get', function (Request $request) {
            $isBrowserStack = app()->environment('local')
                || (app()->environment('testing') && (bool) config('app.allow_admin_e2e_fixtures'));
            $limit = $isBrowserStack
                ? max(120, (int) config('app.browser_test_read_rate_limit'))
                : 120;

            return Limit::perMinute($limit)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('traveler', function (Request $request) {
            $isBrowserStack = app()->environment('local')
                || (app()->environment('testing') && (bool) config('app.allow_admin_e2e_fixtures'));
            $limit = $isBrowserStack
                ? max(120, (int) config('app.browser_test_read_rate_limit'))
                : 120;

            return Limit::perMinute($limit)->by($request->user()?->id ?: $request->ip());
        });

        // Spec 016: blog public rate limiters (120/min per IP)
        RateLimiter::for('blog', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('blog_detail', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });
    }

    /**
     * Whether the current console invocation is a Composer/discovery or
     * build-only artisan command that legitimately runs before real secrets
     * exist (e.g. during container builds or `composer install`), and which
     * therefore must not be blocked by the payment configuration guard.
     */
    private function runningBuildOnlyConsoleCommand(): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $command = $_SERVER['argv'][1] ?? null;

        return in_array($command, [
            'package:discover',
            'vendor:publish',
            'config:clear',
            'cache:clear',
            'view:clear',
            'route:clear',
            'clear-compiled',
            'optimize:clear',
        ], true);
    }
}
