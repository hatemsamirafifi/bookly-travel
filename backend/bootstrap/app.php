<?php

use App\Domains\Partner\Exceptions\TeamApiException;
use App\Domains\Partner\Middleware\PartnerRoleMiddleware;
use App\Domains\Payment\Exceptions\InvalidDateRangeException;
use App\Domains\Payment\Exceptions\StatementNotFiscalInvoiceException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Exceptions\UnsupportedExportFormatException;
use App\Http\Middleware\AdminPermissionMiddleware;
use App\Http\Middleware\RateLimitSearchMiddleware;
use App\Http\Middleware\RefreshTokenExpiry;
use App\Http\Middleware\RoleMiddleware;
use App\Providers\Filament\AdminPanelProvider;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        AdminPanelProvider::class,
    ])
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->prefix('api/public')
                ->group(base_path('routes/api/public.php'));

            Route::middleware('api')
                ->prefix('api/partner')
                ->group(base_path('routes/api/partner.php'));

            Route::middleware('api')
                ->prefix('api/admin')
                ->group(base_path('routes/api/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'partner' => PartnerRoleMiddleware::class,
            'admin.can' => AdminPermissionMiddleware::class,
            // Spec 006 — emits the contract 429 body + X-RateLimit-* headers +
            // localized message for the public search & discovery surface only.
            'rate.limit' => RateLimitSearchMiddleware::class,
            // Spec 001 FR-012 — sliding-window session expiry (extend on use).
            'refresh.token' => RefreshTokenExpiry::class,
        ]);

        // H-01 — guests hitting api/* must never be redirected to /login:
        // returning null hands the request to Sanctum's AuthenticationException
        // path, which withExceptions() below renders as a JSON 401. Web guests
        // keep the /login redirect.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');

        // Spec 019 T011 + EGM-005 D1 — opaque draft snapshots must round-trip exactly as
        // authored (padded/empty strings preserved). Skip BOTH global string
        // normalizers ONLY for authenticated draft-save/update endpoints; route
        // auth and owner policy are unchanged, and every canonical
        // create/update/source/publish request keeps trim/null normalization.
        $draftSnapshotRequest = fn (Request $request) => ($request->isMethod('POST')
            && ($request->is('api/partner/tours/*/drafts/save') || $request->is('api/partner/tours/drafts')))
            || ($request->isMethod('PUT') && $request->is('api/partner/tours/drafts/*'));
        $middleware->trimStrings(except: [$draftSnapshotRequest]);
        $middleware->convertEmptyStringsToNull(except: [$draftSnapshotRequest]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(static function (Response $response, Throwable $exception, Request $request): Response {
            if ($request->is(
                'api/partner/booking-messages',
                'api/partner/bookings/*/messages',
                'api/partner/bookings/*/messages/*',
                'api/partner/finance',
                'api/partner/finance/*',
                'api/partner/stripe/onboard',
                'api/partner/bookings/*/finance',
                'api/partner/bookings/*/support-requests',
                'api/partner/bookings/*/support-requests/*',
                'api/partner/team',
                'api/partner/team/*',
                'api/public/team-invitations/*',
                'api/public/traveler/booking-messages',
                'api/public/traveler/bookings/*/messages',
                'api/public/traveler/bookings/*/messages/*',
                'api/admin/financial-recovery/quarantine',
                'api/admin/financial-recovery/quarantine/*',
            )) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return;
            }

            // H-01 — unauthenticated API requests consistently receive a JSON
            // 401 (regardless of the Accept header), never Laravel's default
            // redirect-to-login which yields a 301 text/html response.
            if ($exception instanceof AuthenticationException) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            // Validation and HttpResponseException retain Laravel's structured contracts.
            if ($exception instanceof ValidationException
                || $exception instanceof HttpResponseException) {
                return;
            }

            if ($exception instanceof TeamApiException) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'error_code' => $exception->errorCode,
                ], $exception->getStatusCode(), $exception->getHeaders());
            }

            if ($exception instanceof UnsupportedExportFormatException
                || $exception instanceof StatementNotFiscalInvoiceException
                || $exception instanceof UnsupportedCurrencyException
                || $exception instanceof InvalidDateRangeException) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'error_code' => $exception::ERROR_CODE,
                ], $exception->getStatusCode(), $exception->getHeaders());
            }

            if ($exception instanceof ServiceUnavailableHttpException
                && $request->is('api/partner/finance', 'api/partner/finance/*')) {
                return response()->json([
                    'message' => 'The finance governance audit entry could not be recorded.',
                    'error_code' => 'AUDIT_LOG_UNAVAILABLE',
                ], 503, $exception->getHeaders());
            }

            if ($exception instanceof ServiceUnavailableHttpException
                && $request->is('api/partner/team', 'api/partner/team/*', 'api/public/team-invitations/*')) {
                return response()->json([
                    'message' => 'The team governance audit entry could not be recorded.',
                    'error_code' => 'TEAM_AUDIT_INSECURE_WRITE',
                ], 503, $exception->getHeaders());
            }

            $status = $exception instanceof HttpExceptionInterface
                ? $exception->getStatusCode() : 500;
            $headers = $exception instanceof HttpExceptionInterface
                ? $exception->getHeaders() : [];
            $message = $status >= 500
                ? 'An unexpected error occurred. Please try again later.'
                : ($status === 404 ? 'Not found.' : $exception->getMessage());

            return response()->json(['message' => $message], $status, $headers);
        });
    })->create();

// Prevent Laravel 11's vendor/laravel/framework/config/database.php from being
// loaded on boot; PHP 8.5 deprecates its unguarded PDO::MYSQL_ATTR_SSL_CA
// constants. All framework config files and default keys live in config/.
$app->dontMergeFrameworkConfiguration();

return $app;
