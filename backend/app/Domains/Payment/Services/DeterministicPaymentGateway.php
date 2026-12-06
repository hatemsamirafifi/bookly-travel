<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\PaymentIntentState;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use LogicException;
use UnexpectedValueException;

/**
 * Local/test payment adapter for deterministic browser and API verification.
 * The service provider refuses to resolve this adapter outside local/testing.
 */
class DeterministicPaymentGateway implements PaymentGateway, PaymentRecoveryGateway
{
    public function __construct()
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('The deterministic payment gateway is restricted to local and testing environments.');
        }
    }

    public function createPaymentIntent(
        int $amount,
        string $currency,
        string $idempotencyKey,
        ?string $destinationAccountId = null,
        ?int $applicationFeeAmount = null,
        array $metadata = []
    ): string {
        $digest = hash_hmac(
            'sha256',
            implode('|', [$amount, strtoupper($currency), $idempotencyKey]),
            (string) config('app.key'),
        );

        return 'pi_test_' . substr($digest, 0, 24) . '_secret_' . substr($digest, 24);
    }

    public function refund(
        string $paymentIntentId,
        ?string $idempotencyKey = null,
        bool $reverseTransfer = false,
        bool $refundApplicationFee = false
    ): string {
        // The deterministic adapter has no external resource, so the Connect
        // refund flags (transfer reversal, application fee return) are no-ops
        // here; they only shape the real StripeService call.
        return 're_test_' . substr(hash_hmac(
            'sha256',
            $paymentIntentId . '|' . ($idempotencyKey ?? ''),
            (string) config('app.key'),
        ), 0, 32);
    }

    public function cancelPaymentIntent(string $intentId): void
    {
        Cache::store('database')->forever('deterministic:intent-canceled:' . $intentId, true);
    }

    public function retrieveCharge(string $chargeId, string $account, bool $livemode): ?ChargeFacts
    {
        $this->assertTestScope($account, $livemode);
        $payment = Payment::query()->where('type', 'charge')->where('metadata->deterministic_charge_id', $chargeId)->first();

        return $payment === null ? null : $this->capturedPayment($payment);
    }

    public function retrieveCaptureForIntent(string $intentId, string $account, bool $livemode): ?ChargeFacts
    {
        $this->assertTestScope($account, $livemode);
        $payment = Payment::query()->where('type', 'charge')->where('stripe_payment_intent_id', $intentId)->first();

        return $payment === null ? null : $this->capturedPayment($payment);
    }

    public function retrieveCaptureForInvoice(string $invoiceId, string $account, bool $livemode): ?ChargeFacts
    {
        $this->assertTestScope($account, $livemode);

        return null;
    }

    public function paymentIntentRequestId(string $intentId, string $account, bool $livemode): ?string
    {
        $this->assertTestScope($account, $livemode);

        return PaymentIntentRequest::query()->where('stripe_payment_intent_id', $intentId)->value('id');
    }

    public function retrieveIntentState(string $intentId, int $amount, string $currency, string $account, bool $livemode): ?PaymentIntentState
    {
        $this->assertTestScope($account, $livemode);
        $payment = Payment::query()->where('type', 'charge')->where('stripe_payment_intent_id', $intentId)->first();
        if ($payment === null || $payment->amount !== $amount || $payment->currency !== strtoupper($currency)) {
            return null;
        }
        if (in_array($payment->status, ['succeeded', 'refunded'], true)) {
            return new PaymentIntentState('succeeded', null);
        }
        if (Cache::store('database')->has('deterministic:intent-canceled:' . $intentId)) {
            return new PaymentIntentState('canceled', null);
        }

        $secret = $payment->metadata['client_secret'] ?? PaymentIntentRequest::query()
            ->where('stripe_payment_intent_id', $intentId)->first()?->client_secret;

        return new PaymentIntentState('requires_payment_method', $secret);
    }

    public function refundsForCharge(string $chargeId, string $account, bool $livemode): array
    {
        $this->assertTestScope($account, $livemode);

        return array_column($this->refundResponses($chargeId), 'facts');
    }

    public function requestRefund(
        ChargeFacts $capture,
        string $key,
        ?int $amount,
        bool $reverse,
        bool $refundFee,
        bool $legacyIntentRequest = false,
    ): RefundFacts {
        $this->assertTestScope($capture->account, $capture->livemode);
        $cacheKey = 'deterministic:refunds:' . $capture->id;
        $cache = Cache::store('database');
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new UnexpectedValueException('The deterministic refund store requires atomic locks.');
        }

        return $store->lock($cacheKey, 10)->block(5, function () use ($cache, $cacheKey, $capture, $key, $amount, $reverse, $refundFee, $legacyIntentRequest): RefundFacts {
            $responses = $this->refundResponses($capture->id);
            $fingerprint = [$amount, $reverse, $refundFee, $legacyIntentRequest];
            if (isset($responses[$key])) {
                if ($responses[$key]['request'] !== $fingerprint) {
                    throw new UnexpectedValueException('The deterministic refund request changed during replay.');
                }

                return $responses[$key]['facts'];
            }

            $refunded = array_sum(array_map(fn (array $response): int => $response['facts']->amount, $responses));
            $remaining = $capture->amount - $refunded;
            $requested = $legacyIntentRequest ? $remaining : $amount;
            if ($requested === null || $requested <= 0 || $requested > $remaining) {
                throw new UnexpectedValueException('The deterministic refund amount is invalid.');
            }

            $refund = new RefundFacts(
                're_det_' . substr(hash('sha256', $capture->id . '|' . $key), 0, 32),
                $capture->id,
                $capture->paymentIntentId,
                $requested,
                $capture->currency,
                $capture->account,
                $capture->livemode,
                'succeeded',
            );
            $responses[$key] = ['request' => $fingerprint, 'facts' => $refund];
            $cache->forever($cacheKey, $responses);

            return $refund;
        });
    }

    /** @return array<string, array{request: list<int|bool|null>, facts: RefundFacts}> */
    private function refundResponses(string $chargeId): array
    {
        return Cache::store('database')->get('deterministic:refunds:' . $chargeId, []);
    }

    private function capturedPayment(Payment $payment): ?ChargeFacts
    {
        if (! in_array($payment->status, ['succeeded', 'refunded'], true)
            || ! preg_match('/\Api_test_[a-f0-9]{24}\z/', $payment->stripe_payment_intent_id)) {
            return null;
        }

        return new ChargeFacts(
            'ch_det_' . substr(hash('sha256', $payment->stripe_payment_intent_id), 0, 32),
            $payment->stripe_payment_intent_id,
            $payment->amount,
            $payment->currency,
            'platform',
            false,
            cardBrand: $payment->card_brand,
            cardLastFour: $payment->card_last_four,
        );
    }

    private function assertTestScope(string $account, bool $livemode): void
    {
        if ($account !== 'platform' || $livemode) {
            throw new UnexpectedValueException('The deterministic gateway only supports the test platform scope.');
        }
    }
}
