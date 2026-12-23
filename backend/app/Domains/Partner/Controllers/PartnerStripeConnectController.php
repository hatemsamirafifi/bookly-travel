<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Payment\Services\StripeConnectService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class PartnerStripeConnectController extends Controller
{
    public function __construct(
        protected StripeConnectService $connectService
    ) {}

    public function status(Request $request): JsonResponse
    {
        $partner = $request->user()->partner;

        if (! $partner) {
            return response()->json([
                'message' => 'Partner record not found.',
            ], 404);
        }

        $status = $this->connectService->syncAccountStatus($partner);

        return response()->json([
            'data' => $status,
        ]);
    }

    public function onboard(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401, 'Unauthenticated.');

        /** @var mixed $token */
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken
            && $token->exists
            && ! PersonalAccessToken::query()->whereKey($token->getKey())->exists()) {
            abort(401, 'Unauthenticated.');
        }

        if (PartnerReadAccess::isRestricted($user)) {
            abort(403, 'Onboarding requires an unrestricted supplier owner credential.');
        }

        $freshUser = User::query()->whereKey($user->getKey())->first();
        if (! $freshUser instanceof User
            || $freshUser->role !== 'partner'
            || ($freshUser->status ?? 'active') !== 'active') {
            abort(403, 'Active supplier owner account required.');
        }

        $partner = Partner::query()->where('user_id', $freshUser->id)->first();
        if (! $partner) {
            return response()->json([
                'message' => 'Partner record not found.',
            ], 404)->header('Cache-Control', 'private, no-store');
        }

        if ($partner->role !== 'partner'
            || ! $partner->is_active
            || in_array($partner->onboarding_status, ['suspended', 'rejected'], true)) {
            abort(403, 'Active eligible supplier owner required for onboarding.');
        }

        $validated = $request->validate([
            'return_url' => ['nullable', 'url'],
            'refresh_url' => ['nullable', 'url'],
            'country' => ['nullable', 'string', 'size:2'],
        ]);

        $defaultBase = config('app.frontend_url', 'http://localhost:3000');
        $returnUrl = $validated['return_url'] ?? "{$defaultBase}/partner/settings/payouts?status=success";
        $refreshUrl = $validated['refresh_url'] ?? "{$defaultBase}/partner/settings/payouts?status=refresh";

        if (isset($validated['return_url'])) {
            $this->assertAllowedOrigin((string) $validated['return_url'], 'return_url');
        }
        if (isset($validated['refresh_url'])) {
            $this->assertAllowedOrigin((string) $validated['refresh_url'], 'refresh_url');
        }

        if (empty($partner->stripe_account_id)) {
            $this->connectService->createExpressAccount(
                $partner,
                country: $validated['country'] ?? 'US',
            );
        }

        $url = $this->connectService->createAccountLink($partner, $returnUrl, $refreshUrl);

        return response()->json([
            'url' => $url,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function assertAllowedOrigin(string $url, string $field): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw ValidationException::withMessages([$field => ['Invalid redirect URL.']]);
        }

        $origin = "{$scheme}://{$host}{$port}";
        $allowed = [];
        foreach ([config('app.frontend_url', 'http://localhost:3000'), config('app.url')] as $base) {
            if (! is_string($base) || trim($base) === '') {
                continue;
            }
            $baseParts = parse_url($base);
            $baseScheme = strtolower((string) ($baseParts['scheme'] ?? ''));
            $baseHost = strtolower((string) ($baseParts['host'] ?? ''));
            $basePort = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';
            if ($baseScheme !== '' && $baseHost !== '') {
                $allowed["{$baseScheme}://{$baseHost}{$basePort}"] = true;
            }
        }

        if (! isset($allowed[$origin])) {
            throw ValidationException::withMessages([$field => ['Redirect URL origin is not allowed.']]);
        }
    }

    public function dashboard(Request $request): JsonResponse
    {
        $partner = $request->user()->partner;

        if (! $partner) {
            return response()->json([
                'message' => 'Partner record not found.',
            ], 404);
        }

        if (empty($partner->stripe_account_id)) {
            return response()->json([
                'message' => 'Partner does not have a connected Stripe account yet.',
            ], 422);
        }

        try {
            $url = $this->connectService->createLoginLink($partner);

            return response()->json([
                'url' => $url,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Could not generate dashboard link. Please complete onboarding first.',
            ], 422);
        }
    }
}
