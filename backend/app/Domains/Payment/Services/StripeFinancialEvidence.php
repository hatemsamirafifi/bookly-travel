<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;

final class StripeFinancialEvidence
{
    public const EVENT_TYPES = [
        'payment_intent.succeeded', 'charge.succeeded', 'charge.refunded',
        'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated', 'invoice.paid',
    ];

    public static function fromEvent(array $event): array
    {
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $card = is_array($object['payment_method_details']['card'] ?? null) ? $object['payment_method_details']['card'] : [];
        $account = $event['account'] ?? 'platform';
        $status = $object['status'] ?? null;
        $id = $object['id'] ?? null;

        return [
            'account' => $account === 'platform' ? $account : self::id($account, 'acct_'),
            'livemode' => self::boolean($event['livemode'] ?? $object['livemode'] ?? null),
            'id' => self::id($id, 'pi_') ?? self::id($id, 'ch_') ?? self::id($id, 're_') ?? self::id($id, 'in_'),
            'intent' => self::id(self::objectId($object['payment_intent'] ?? null), 'pi_'),
            'charge' => self::id(self::objectId($object['charge'] ?? $object['latest_charge'] ?? null), 'ch_'),
            'invoice' => self::id(self::objectId($object['invoice'] ?? null), 'in_'),
            'amount_received' => self::integer($object['amount_received'] ?? $object['amount_captured'] ?? null),
            'amount' => self::integer($object['amount'] ?? null),
            'amount_paid' => self::integer($object['amount_paid'] ?? null),
            'currency' => self::currency($object['currency'] ?? null),
            'status' => in_array($status, ['succeeded', 'pending', 'failed', 'canceled', 'requires_action', 'paid'], true) ? $status : null,
            'captured' => self::boolean($object['captured'] ?? null),
            'paid_out_of_band' => self::boolean($object['paid_out_of_band'] ?? null),
            'card_brand' => is_string($card['brand'] ?? null) && preg_match('/^[a-z0-9_]{1,24}$/D', $card['brand']) ? $card['brand'] : null,
            'card_last_four' => is_string($card['last4'] ?? null) && preg_match('/^[0-9]{4}$/D', $card['last4']) ? $card['last4'] : null,
        ];
    }

    public static function scope(array $facts): bool
    {
        return is_bool($facts['livemode'] ?? null)
            && (($facts['account'] ?? null) === 'platform' || self::id($facts['account'] ?? null, 'acct_') !== null);
    }

    public static function signedCapture(string $type, array $facts): ?ChargeFacts
    {
        $isIntent = $type === 'payment_intent.succeeded';
        $amount = $facts['amount_received'] ?? null;
        $currency = self::currency($facts['currency'] ?? null);
        $charge = self::id($isIntent ? ($facts['charge'] ?? null) : ($facts['id'] ?? null), 'ch_');
        if ($charge === null || $currency === null || ! is_int($amount) || $amount <= 0
            || ($facts['status'] ?? null) !== 'succeeded'
            || (! $isIntent && ($facts['captured'] ?? null) !== true)) {
            return null;
        }

        return new ChargeFacts($charge, self::id($isIntent ? $facts['id'] : ($facts['intent'] ?? null), 'pi_'),
            $amount, $currency, $facts['account'], $facts['livemode'], self::id($facts['invoice'] ?? null, 'in_'),
            $facts['card_brand'] ?? null, $facts['card_last_four'] ?? null);
    }

    public static function signedRefund(array $facts): ?RefundFacts
    {
        $refund = self::id($facts['id'] ?? null, 're_');
        $charge = self::id($facts['charge'] ?? null, 'ch_');
        $amount = $facts['amount'] ?? null;
        $status = $facts['status'] ?? null;
        $currency = self::currency($facts['currency'] ?? null);
        if ($refund === null || $charge === null || $currency === null || ! is_int($amount) || $amount <= 0
            || ! in_array($status, ['succeeded', 'pending', 'failed', 'canceled', 'requires_action'], true)) {
            return null;
        }

        return new RefundFacts($refund, $charge, self::id($facts['intent'] ?? null, 'pi_'),
            $amount, $currency, $facts['account'], $facts['livemode'], $status);
    }

    public static function id(mixed $id, string $prefix): ?string
    {
        return is_string($id) && str_starts_with($id, $prefix) && strlen($id) > strlen($prefix)
            && strlen($id) <= 255 && preg_match('/^[A-Za-z0-9_]+$/D', $id) === 1 ? $id : null;
    }

    private static function objectId(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return is_string($id) ? $id : null;
    }

    private static function currency(mixed $currency): ?string
    {
        return is_string($currency) && preg_match('/^[A-Za-z]{3}$/D', $currency) === 1 ? strtoupper($currency) : null;
    }

    private static function integer(mixed $number): ?int
    {
        return is_int($number) ? $number : null;
    }

    private static function boolean(mixed $flag): ?bool
    {
        return is_bool($flag) ? $flag : null;
    }
}
