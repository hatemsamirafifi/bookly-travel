<?php

namespace App\Domains\Payment\Services;

use App\Domains\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;
use Stripe\Event;

class InvoiceWebhookDocuments
{
    public function recordFromEvent(Event $event, string $fallbackStatus): ?Booking
    {
        // StripeInvoiceService creates invoices on the platform account.
        if (data_get($event, 'account') !== null) {
            return null;
        }

        $invoice = data_get($event, 'data.object');
        $invoiceId = data_get($invoice, 'id');
        if (! is_string($invoiceId) || $invoiceId === '') {
            return null;
        }

        $status = data_get($invoice, 'status');
        $hostedUrl = data_get($invoice, 'hosted_invoice_url');
        $invoicePdf = data_get($invoice, 'invoice_pdf');

        return $this->record(
            $invoiceId,
            $fallbackStatus === 'paid' || ! in_array($status, ['draft', 'open', 'paid', 'uncollectible', 'void'], true) ? $fallbackStatus : $status,
            is_string($hostedUrl) && $hostedUrl !== '' ? $hostedUrl : null,
            is_string($invoicePdf) && $invoicePdf !== '' ? $invoicePdf : null,
        );
    }

    public function record(string $invoiceId, string $status, ?string $hostedUrl, ?string $invoicePdf): ?Booking
    {
        return DB::transaction(function () use ($invoiceId, $status, $hostedUrl, $invoicePdf): ?Booking {
            $booking = Booking::query()->where('stripe_invoice_id', $invoiceId)->lockForUpdate()->first();

            if ($booking === null || ($booking->stripe_invoice_status === 'paid' && $status !== 'paid')) {
                return $booking;
            }

            $booking->update([
                'stripe_invoice_url' => $hostedUrl ?: $booking->stripe_invoice_url,
                'stripe_invoice_pdf' => $invoicePdf ?: $booking->stripe_invoice_pdf,
                'stripe_invoice_status' => $status,
            ]);

            return $booking;
        });
    }
}
