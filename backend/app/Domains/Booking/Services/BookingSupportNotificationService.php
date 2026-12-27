<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Notification;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerSettings;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

class BookingSupportNotificationService
{
    public const TYPE_RESOLVED = 'booking_support_resolved';

    public const SUPPORTED_LOCALES = ['en', 'es', 'it'];

    public function resolveLocale(BookingSupportRequest $case): string
    {
        $case->loadMissing(['acceptedSupplier.settings', 'acceptedSupplier.user', 'creator']);

        $supplier = $case->acceptedSupplier;
        $settings = $supplier instanceof Partner ? $supplier->settings : null;
        $owner = $supplier instanceof Partner ? $supplier->user : null;
        $creator = $case->creator;

        $candidates = [
            $settings instanceof PartnerSettings ? $settings->locale : null,
            $owner instanceof User ? $owner->locale : null,
            $creator instanceof User ? $creator->locale : null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $value = trim($candidate);
            if ($value === '') {
                continue;
            }
            $primary = strtolower(explode('-', str_replace('_', '-', $value), 2)[0]);
            if (in_array($primary, self::SUPPORTED_LOCALES, true)) {
                return $primary;
            }
        }

        return 'en';
    }

    public function notifyResolved(BookingSupportRequest $case): Notification
    {
        if ($case->status !== BookingSupportRequest::STATUS_RESOLVED) {
            throw new InvalidArgumentException('Support request must be resolved before notifying.');
        }

        $case->loadMissing('booking');
        $booking = $case->booking;
        if (! $booking instanceof Booking) {
            throw new RuntimeException('Support request booking is missing.');
        }

        $existing = Notification::query()
            ->where('partner_id', $case->accepted_partner_id)
            ->where('type', self::TYPE_RESOLVED)
            ->whereRaw("data->>'case_reference' = ?", [$case->reference])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $case->loadMissing(['acceptedSupplier.settings', 'acceptedSupplier.user', 'creator']);

        $locale = $this->resolveLocale($case);
        $bookingReference = (string) $booking->reference;

        $notification = Notification::create([
            'partner_id' => (int) $case->accepted_partner_id,
            'type' => self::TYPE_RESOLVED,
            'title' => __('support.resolved_notification.title', [], $locale),
            'body' => __('support.resolved_notification.body', [
                'case_reference' => $case->reference,
                'booking_reference' => $bookingReference,
            ], $locale),
            'data' => [
                'case_reference' => $case->reference,
                'booking_reference' => $bookingReference,
                'category' => $case->category,
                'locale' => $locale,
                'action_url' => "/{$locale}/partner/bookings/{$bookingReference}?support_request={$case->reference}",
            ],
        ]);

        if (! $notification->exists) {
            throw new RuntimeException('The support resolution notification could not be recorded.');
        }

        return $notification;
    }
}
