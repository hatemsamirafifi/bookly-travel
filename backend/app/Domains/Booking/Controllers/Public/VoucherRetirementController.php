<?php

namespace App\Domains\Booking\Controllers\Public;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Phase A6 — Legacy ticket retirement (D05/U4): single tombstone handler for
 * BOTH retired voucher surfaces (GET|HEAD):
 *
 *   /api/public/v/{reference}
 *   /api/public/traveler/bookings/{reference}/voucher
 *
 * Every caller — anonymous or authenticated, any segment — receives the same
 * uniform HTTP 410 Gone. No booking lookup, no route-model binding, no
 * reference parsing or echo (byte-identical body per locale) and no file
 * access: no existence, shape or timing signal leaks. Historical voucher
 * files and metadata stay preserved in place (D05/U5); ordinary protected
 * booking routes are untouched.
 *
 * Locale: stateless q-weighted Accept-Language negotiation over EN/ES/IT
 * with an `en` fallback (see negotiatedLocale) — no app-locale mutation,
 * no session, no DB. Headers: no-store, noindex/nofollow, no-referrer,
 * Vary Accept-Language.
 */
class VoucherRetirementController extends Controller
{
    public const CODE = 'VOUCHER_RETIRED';

    /**
     * Static, stable localized copy — byte-identical within a locale for
     * every reference value on both retired routes (generic sign-in/support
     * guidance, no existence disclosure).
     */
    private const MESSAGES = [
        'en' => 'Vouchers have been retired. Sign in to your Bookly account to view your bookings, or contact customer support.',
        'es' => 'Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.',
        'it' => 'I voucher non sono più disponibili. Accedi al tuo account Bookly per visualizzare le tue prenotazioni o contatta l\'assistenza clienti.',
    ];

    private const HEADERS = [
        'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Vary' => 'Accept-Language',
    ];

    /** GET|HEAD /api/public/v/{reference} — retired public verification. */
    public function show(Request $request): JsonResponse
    {
        return $this->gone($request);
    }

    /** GET|HEAD /api/public/traveler/bookings/{reference}/voucher — retired download. */
    public function download(Request $request): JsonResponse
    {
        return $this->gone($request);
    }

    /**
     * The one 410 builder for both tombstones. Route::get() serves HEAD
     * automatically with an empty HTTP body (the framework strips the
     * response content for HEAD while keeping the status and headers).
     */
    private function gone(Request $request): JsonResponse
    {
        return response()->json(
            [
                'message' => self::MESSAGES[$this->negotiatedLocale($request)],
                'code' => self::CODE,
            ],
            410,
            self::HEADERS,
        );
    }

    /**
     * Stateless q-weighted Accept-Language negotiation (EN/ES/IT, fallback
     * `en`): split on `,`; per tag take the base subtag before `-`,
     * lowercased. The first `q` parameter wins (case-insensitive name,
     * basic trimming); its value must be an RFC 9110 qvalue (`0`/`1` with
     * up to 3 fractional digits) or the entry falls back to 1.0; `q=0`
     * entries are excluded. The highest supported `q` wins with input order
     * breaking ties; a missing/malformed/unsupported header falls to `en`.
     */
    private function negotiatedLocale(Request $request): string
    {
        $best = null;
        $bestQ = null;

        foreach (explode(',', (string) $request->headers->get('Accept-Language')) as $tag) {
            $parts = explode(';', $tag);
            $base = strtolower(trim(explode('-', trim((string) $parts[0]))[0]));

            $q = 1.0;
            foreach (array_slice($parts, 1) as $param) {
                $param = strtolower(trim($param));
                if (! str_starts_with($param, 'q=')) {
                    continue;
                }

                // First `q` wins; the value must be an RFC 9110 qvalue or the
                // entry falls back to the default 1.0.
                $raw = trim(substr($param, 2));
                if (preg_match('/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/', $raw) === 1) {
                    $q = (float) $raw;
                }

                break;
            }

            if ($q <= 0.0 || ! in_array($base, ['en', 'es', 'it'], true)) {
                continue;
            }

            if ($bestQ === null || $q > $bestQ) {
                $best = $base;
                $bestQ = $q;
            }
        }

        return $best ?? 'en';
    }
}
