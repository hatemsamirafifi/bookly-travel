<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\PaymentIntentState;
use App\Domains\Payment\DTOs\RefundFacts;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\StripeObject;
use UnexpectedValueException;

class StripeService implements PaymentGateway, PaymentRecoveryGateway
{
    private ?StripeClient $client = null;

    /**
     * Build the per-instance StripeClient lazily. Constructing it eagerly in
     * the constructor crashed container resolution in any environment where
     * `services.stripe.secret` is unset (the stripe-php client rejects null
     * AND empty-string keys at construction) — breaking routes that merely
     * inject the service without calling Stripe. Lazy init matches the old
     * global `Stripe::setApiKey(null)` tolerance: a missing secret only
     * surfaces when an actual API call is attempted, which is the correct
     * failure point (and callers like ProcessRefundAction catch it).
     *
     * Staging/production fail closed here before any client is built: the
     * PaymentConfigurationGuard rejects a missing or mode-mismatched
     * configuration (local/testing return early, keeping the tolerant
     * behavior fixtures rely on).
     */
    private function client(): StripeClient
    {
        if ($this->client === null) {
            app(PaymentConfigurationGuard::class)->assertValid();

            $this->client = new StripeClient(config('services.stripe.secret') ?? '');
        }

        return $this->client;
    }

    public function createPaymentIntent(
        int $amount,
        string $currency,
        string $idempotencyKey,
        ?string $destinationAccountId = null,
        ?int $applicationFeeAmount = null,
        array $metadata = []
    ): string {
        $params = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'automatic_payment_methods' => [
                'enabled' => true,
            ],
            'metadata' => array_merge([
                'origin' => 'bookly-travel',
            ], $metadata),
        ];

        if ($destinationAccountId) {
            $params['transfer_data'] = [
                'destination' => $destinationAccountId,
            ];
            if ($applicationFeeAmount !== null && $applicationFeeAmount > 0) {
                $params['application_fee_amount'] = $applicationFeeAmount;
            }
        }

        // The idempotency key is a REQUEST OPTION, not a body param: the SDK
        // turns opts['idempotency_key'] into the Idempotency-Key HTTP header.
        // Passing it inside $params sent it as an unsupported body parameter
        // instead (stripe-php even warns when it finds option keys in params).
        $intent = $this->client()->paymentIntents->create(
            $params,
            ['idempotency_key' => $idempotencyKey],
        );

        return $intent->client_secret;
    }

    public function refund(
        string $paymentIntentId,
        ?string $idempotencyKey = null,
        bool $reverseTransfer = false,
        bool $refundApplicationFee = false
    ): string {
        $params = ['payment_intent' => $paymentIntentId];

        // Stripe Connect destination charges: reverse the transfer to the
        // connected account and return the platform's application fee.
        if ($reverseTransfer) {
            $params['reverse_transfer'] = true;
        }

        if ($refundApplicationFee) {
            $params['refund_application_fee'] = true;
        }

        // Idempotency key as a REQUEST OPTION (HTTP header), never a body param.
        $opts = $idempotencyKey !== null ? ['idempotency_key' => $idempotencyKey] : [];

        $refund = $this->client()->refunds->create($params, $opts);

        return $refund->id;
    }

    public function retrieveCharge(string $chargeId, string $account, bool $livemode): ?ChargeFacts
    {
        $opts = $this->accountOptions($account, $livemode);
        $charge = $this->read(fn () => $this->client()->charges->retrieve($chargeId, [], $opts));
        if ($charge === null) {
            return null;
        }

        $this->assertIdentity($charge, $chargeId, $livemode);
        if ($charge->captured !== true || $charge->paid !== true || $charge->status !== 'succeeded') {
            return null;
        }

        $card = $charge->payment_method_details['card'] ?? null;
        $brand = $card['brand'] ?? null;
        $lastFour = $card['last4'] ?? null;

        return new ChargeFacts(
            $chargeId,
            $this->objectId($charge->payment_intent),
            $this->verifiedAmount($charge->amount_captured),
            $this->verifiedCurrency($charge->currency),
            $account,
            $livemode,
            $this->objectId($charge->invoice),
            is_string($brand) && preg_match('/\A[a-z0-9_]{1,20}\z/', $brand) ? $brand : null,
            is_string($lastFour) && preg_match('/\A[0-9]{4}\z/', $lastFour) ? $lastFour : null,
        );
    }

    public function retrieveCaptureForIntent(string $intentId, string $account, bool $livemode): ?ChargeFacts
    {
        $intent = $this->retrieveIntent($intentId, $account, $livemode);
        $chargeId = $this->objectId($intent?->latest_charge);
        if ($intent?->status !== 'succeeded' || $chargeId === null) {
            return null;
        }

        $capture = $this->retrieveCharge($chargeId, $account, $livemode);
        if ($capture !== null && ($capture->paymentIntentId !== $intentId
            || $capture->amount !== $intent->amount_received
            || $capture->currency !== $this->verifiedCurrency($intent->currency))) {
            throw new UnexpectedValueException('Stripe returned inconsistent PaymentIntent capture facts.');
        }

        return $capture;
    }

    public function retrieveCaptureForInvoice(string $invoiceId, string $account, bool $livemode): ?ChargeFacts
    {
        $opts = $this->accountOptions($account, $livemode);
        $invoice = $this->read(fn () => $this->client()->invoices->retrieve($invoiceId, [], $opts));
        if ($invoice === null) {
            return null;
        }
        $this->assertIdentity($invoice, $invoiceId, $livemode);
        if ($invoice->paid !== true || $invoice->paid_out_of_band === true) {
            return null;
        }

        $chargeId = $this->objectId($invoice->charge);
        $intentId = $this->objectId($invoice->payment_intent);
        $capture = match (true) {
            $chargeId !== null => $this->retrieveCharge($chargeId, $account, $livemode),
            $intentId !== null => $this->retrieveCaptureForIntent($intentId, $account, $livemode),
            default => null,
        };
        if ($capture === null) {
            return null;
        }
        if (($capture->invoiceId !== null && $capture->invoiceId !== $invoiceId)
            || ($intentId !== null && $capture->paymentIntentId !== $intentId)
            || $capture->currency !== $this->verifiedCurrency($invoice->currency)) {
            throw new UnexpectedValueException('Stripe returned inconsistent invoice capture facts.');
        }

        return new ChargeFacts($capture->id, $capture->paymentIntentId, $capture->amount, $capture->currency, $account, $livemode, $invoiceId, $capture->cardBrand, $capture->cardLastFour);
    }

    public function paymentIntentRequestId(string $intentId, string $account, bool $livemode): ?string
    {
        $requestId = $this->retrieveIntent($intentId, $account, $livemode)?->metadata['bookly_payment_request_id'] ?? null;

        return is_string($requestId) && Str::isUuid($requestId) ? $requestId : null;
    }

    public function retrieveIntentState(string $intentId, int $amount, string $currency, string $account, bool $livemode): ?PaymentIntentState
    {
        $intent = $this->retrieveIntent($intentId, $account, $livemode);
        if ($intent === null) {
            return null;
        }
        if ($intent->amount !== $amount || $this->verifiedCurrency($intent->currency) !== strtoupper($currency)) {
            throw new UnexpectedValueException('Stripe returned PaymentIntent terms inconsistent with the booking.');
        }

        return new PaymentIntentState($intent->status, $intent->client_secret);
    }

    public function refundsForCharge(string $chargeId, string $account, bool $livemode): array
    {
        $opts = $this->accountOptions($account, $livemode);
        $params = ['charge' => $chargeId, 'limit' => 100];
        $verified = [];
        do {
            $page = $this->client()->refunds->all($params, $opts);
            $rawPage = $page->toArray();
            if (! is_bool($rawPage['has_more'] ?? null) || ! is_array($rawPage['data'] ?? null)
                || ($page->has_more && $page->data === [])) {
                throw new UnexpectedValueException('Stripe returned an incomplete refund listing.');
            }
            foreach ($page->data as $row) {
                $refund = $this->verifiedRefund($row, $chargeId, $account, $livemode);
                if (isset($verified[$refund->id])) {
                    throw new UnexpectedValueException('Stripe returned duplicate refund records.');
                }
                $verified[$refund->id] = $refund;
                $params['starting_after'] = $refund->id;
            }
        } while ($page->has_more);

        return array_values($verified);
    }

    public function requestRefund(
        ChargeFacts $capture,
        string $key,
        ?int $amount,
        bool $reverse,
        bool $refundFee,
        bool $legacyIntentRequest = false,
    ): RefundFacts {
        $opts = $this->accountOptions($capture->account, $capture->livemode) + ['idempotency_key' => $key];
        if ($key === '' || ($legacyIntentRequest && ($capture->paymentIntentId === null || $amount !== null))
            || (! $legacyIntentRequest && ($amount === null || $amount <= 0 || $amount > $capture->amount))) {
            throw new UnexpectedValueException('Invalid frozen Stripe refund request.');
        }

        $params = $legacyIntentRequest
            ? ['payment_intent' => $capture->paymentIntentId]
            : ['charge' => $capture->id, 'amount' => $amount];
        if ($reverse) {
            $params['reverse_transfer'] = true;
        }
        if ($refundFee) {
            $params['refund_application_fee'] = true;
        }

        $refund = $this->verifiedRefund($this->client()->refunds->create($params, $opts), $capture->id, $capture->account, $capture->livemode);
        if (($refund->paymentIntentId !== null && $refund->paymentIntentId !== $capture->paymentIntentId)
            || $refund->currency !== $capture->currency || $refund->amount > $capture->amount
            || ($amount !== null && $refund->amount !== $amount)) {
            throw new UnexpectedValueException('Stripe returned inconsistent refund facts for the requested charge.');
        }

        return $refund;
    }

    private function retrieveIntent(string $intentId, string $account, bool $livemode): ?PaymentIntent
    {
        $opts = $this->accountOptions($account, $livemode);
        $intent = $this->read(fn () => $this->client()->paymentIntents->retrieve($intentId, [], $opts));
        if ($intent !== null) {
            $this->assertIdentity($intent, $intentId, $livemode);
        }

        return $intent;
    }

    /**
     * @template T of StripeObject
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private function read(callable $read): ?StripeObject
    {
        try {
            return $read();
        } catch (InvalidRequestException $exception) {
            if ($exception->getStripeCode() === 'resource_missing') {
                return null;
            }

            throw $exception;
        }
    }

    /** @return array<string, string> */
    private function accountOptions(string $account, bool $livemode): array
    {
        $secret = (string) config('services.stripe.secret', '');
        $configuredMode = match (true) {
            str_starts_with($secret, 'sk_live_'), str_starts_with($secret, 'rk_live_') => true,
            str_starts_with($secret, 'sk_test_'), str_starts_with($secret, 'rk_test_') => false,
            default => null,
        };
        if ($configuredMode !== $livemode || ($account !== 'platform' && ! preg_match('/\Aacct_[A-Za-z0-9_]+\z/', $account))) {
            throw new UnexpectedValueException('Stripe account or mode does not match the requested scope.');
        }

        return $account === 'platform' ? [] : ['stripe_account' => $account];
    }

    private function assertIdentity(StripeObject $object, string $id, bool $livemode): void
    {
        if ($object['id'] !== $id || $object['livemode'] !== $livemode) {
            throw new UnexpectedValueException('Stripe object identity or mode does not match the requested scope.');
        }
    }

    private function verifiedRefund(Refund $refund, string $chargeId, string $account, bool $livemode): RefundFacts
    {
        $id = $this->objectId($refund);
        if ($id === null || $this->objectId($refund->charge) !== $chargeId
            || (isset($refund['livemode']) && $refund['livemode'] !== $livemode)
            || ! in_array($refund->status, ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'], true)) {
            throw new UnexpectedValueException('Stripe returned incomplete or mismatched refund identity.');
        }

        return new RefundFacts(
            $id,
            $chargeId,
            $this->objectId($refund->payment_intent),
            $this->verifiedAmount($refund->amount),
            $this->verifiedCurrency($refund->currency),
            $account,
            $livemode,
            $refund->status,
        );
    }

    private function objectId(mixed $value): ?string
    {
        $id = $value instanceof StripeObject ? ($value['id'] ?? null) : $value;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function verifiedAmount(mixed $value): int
    {
        if (! is_int($value) || $value <= 0) {
            throw new UnexpectedValueException('Stripe returned an invalid financial amount.');
        }

        return $value;
    }

    private function verifiedCurrency(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A[A-Za-z]{3}\z/', $value)) {
            throw new UnexpectedValueException('Stripe returned an invalid currency.');
        }

        return strtoupper($value);
    }

    /**
     * Cancel a PaymentIntent best-effort. Tolerates intents that are already
     * canceled or in a non-cancelable state (e.g. succeeded) — those are not
     * actionable, so we log and return rather than surface a Stripe error.
     */
    public function cancelPaymentIntent(string $intentId): void
    {
        try {
            $this->client()->paymentIntents->cancel($intentId, []);
        } catch (InvalidRequestException $e) {
            Log::warning('Stripe PaymentIntent cancel tolerated non-actionable state', [
                'intent_id' => $intentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Parse the PaymentIntent id from a client_secret (`pi_xxx_secret_yyy`).
     * Centralized so CreateBookingAction and CreatePaymentIntentAction share
     * a single parser. Static + pure so it stays out of the instance's mock
     * surface — tests that mock StripeService for createPaymentIntent/refund
     * don't need to stub the parser too.
     */
    public static function parseIntentId(string $clientSecret): string
    {
        return explode('_secret_', $clientSecret)[0];
    }
}
