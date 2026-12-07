<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Jobs\DeliverBookingNotification;
use App\Domains\Booking\Jobs\SendBookingConfirmationEmail;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingMessage;
use App\Domains\Booking\Models\BookingNotificationIntent as Intent;
use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Models\Partner;
use App\Jobs\SendAdminSlackAlertJob;
use App\Mail\BookingCancelledMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingMessageReceivedMail;
use App\Mail\PartnerBookingCancelledMail;
use App\Mail\PartnerNewBookingMail;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class BookingNotificationIntents
{
    private const ALERT_REPEAT_HOURS = 24;

    public function recordConfirmation(Booking $booking): void
    {
        if ($this->confirmationEligible($booking) && $this->recordBookingRecipients($booking, Intent::CONFIRMATION) !== []) {
            $this->dispatchAfterCommit(new SendBookingConfirmationEmail($booking));
        }
    }

    public function recordCancellation(Booking $booking): void
    {
        if ($booking->status !== Booking::STATUS_CANCELLED) {
            return;
        }

        foreach ($this->recordBookingRecipients($booking, Intent::CANCELLATION) as $intentId) {
            $this->dispatchAfterCommit(new DeliverBookingNotification($intentId));
        }
    }

    public function recordMessage(BookingMessage $message, Booking $booking, User $recipient, string $kind): void
    {
        $intent = Intent::firstOrCreate(['deduplication_key' => "booking-message:{$message->id}:{$kind}:{$recipient->id}"], [
            'booking_id' => $booking->id,
            'purpose' => Intent::MESSAGE,
            'recipient_kind' => $kind,
            'recipient_user_id' => $recipient->id,
            'partner_id' => $kind === Intent::SUPPLIER ? $booking->accepted_partner_id : null,
            'subject_type' => 'booking_message',
            'subject_id' => $message->id,
            'next_attempt_at' => now(),
        ]);

        if ($intent->wasRecentlyCreated) {
            $this->dispatchAfterCommit(new DeliverBookingNotification($intent->id));
        }
    }

    public function recordAdministratorAlert(string $reason, string $subjectType, int $subjectId): void
    {
        if ($subjectId < 1 || ! preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $reason)
            || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $subjectType)) {
            throw new InvalidArgumentException('Administrator notifications require a safe category and local record ID.');
        }

        $intent = Intent::firstOrCreate(['deduplication_key' => "admin:{$subjectType}:{$subjectId}:{$reason}"], [
            'purpose' => Intent::ADMINISTRATOR_ALERT,
            'recipient_kind' => Intent::ADMINISTRATOR,
            'alert_reason' => $reason,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'next_attempt_at' => now(),
        ]);

        $due = $intent->wasRecentlyCreated || Intent::query()->whereKey($intent->id)
            ->where('sent_at', '<=', now()->subHours(self::ALERT_REPEAT_HOURS))
            ->update(['sent_at' => null, 'next_attempt_at' => now()]) === 1;
        if ($due) {
            Log::error('Administrator notification recorded', [
                'reason' => $reason,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ]);
        }

        if (config('services.slack.admin_webhook_url') && $due) {
            $this->dispatchAfterCommit(new DeliverBookingNotification($intent->id));
        }
    }

    public function recoverPending(int $limit = 100): int
    {
        $ids = $this->due()
            ->when(! config('services.slack.admin_webhook_url'),
                fn (Builder $query) => $query->where('purpose', '!=', Intent::ADMINISTRATOR_ALERT))
            ->orderBy('next_attempt_at')->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            $this->dispatchAfterCommit(new DeliverBookingNotification($id));
        }

        return $ids->count();
    }

    public function deliverConfirmation(Booking $booking): void
    {
        $ids = DB::transaction(function () use ($booking): array {
            $current = Booking::query()->lockForUpdate()->find($booking->id);

            return $current && $this->confirmationEligible($current)
                ? $this->recordBookingRecipients($current, Intent::CONFIRMATION)
                : [];
        });

        // A pre-A5 queue payload contains the booking only. Adopt it once and
        // make progress on every recipient even when one transport fails.
        DB::afterCommit(function () use ($ids): void {
            $failure = null;
            foreach ($ids as $id) {
                try {
                    $this->send($id);
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }
            if ($failure) {
                throw $failure;
            }
        });
    }

    public function deliver(int $intentId): void
    {
        DB::afterCommit(fn () => $this->send($intentId));
    }

    /** @return list<int> */
    private function recordBookingRecipients(Booking $booking, string $purpose): array
    {
        $existing = Intent::query()->where('booking_id', $booking->id)->where('purpose', $purpose)->orderBy('id')->pluck('id');
        if ($existing->isNotEmpty()) {
            return array_values($existing->all());
        }

        $booking->loadMissing('tour.partnerRecord');
        $acceptedPartnerId = $booking->getAttribute('accepted_partner_id');
        $partner = $booking->tour?->partnerRecord;
        if ($acceptedPartnerId !== null && $acceptedPartnerId !== $partner?->id) {
            $partner = Partner::find($acceptedPartnerId);
        }

        $ids = [];
        foreach ([Intent::TRAVELER => $booking->traveler_id, Intent::SUPPLIER => $partner?->user_id] as $kind => $userId) {
            if ($userId === null) {
                continue;
            }

            $intent = Intent::firstOrCreate(['deduplication_key' => "booking:{$booking->id}:{$purpose}:{$kind}:{$userId}"], [
                'booking_id' => $booking->id,
                'purpose' => $purpose,
                'recipient_kind' => $kind,
                'recipient_user_id' => $userId,
                'partner_id' => $kind === Intent::SUPPLIER ? $partner?->id : null,
                'next_attempt_at' => now(),
            ]);
            $ids[] = $intent->id;
        }

        return $ids;
    }

    private function confirmationEligible(Booking $booking): bool
    {
        return $booking->confirmation_email_sent_at === null && $booking->anonymized_at === null
            && in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLATION_REQUESTED], true);
    }

    /** @return Builder<Intent> */
    private function due(): Builder
    {
        return Intent::query()->whereNull('sent_at')->whereNull('skipped_at')->where('next_attempt_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()));
    }

    private function claim(int $intentId): ?Intent
    {
        return DB::transaction(function () use ($intentId): ?Intent {
            $intent = $this->due()->lockForUpdate()->find($intentId);
            if (! $intent) {
                return null;
            }

            $intent->forceFill([
                'lease_token' => (string) Str::uuid(),
                'lease_expires_at' => now()->addMinutes(5),
                'attempts' => $intent->attempts + 1,
                'ambiguous_at' => $intent->ambiguous_at ?? ($intent->lease_token ? now() : null),
            ])->save();

            return $intent;
        });
    }

    private function send(int $intentId): void
    {
        $intent = $this->claim($intentId);
        if (! $intent) {
            return;
        }

        if ($intent->purpose === Intent::ADMINISTRATOR_ALERT) {
            $this->sendAdministratorAlert($intent);

            return;
        }

        $booking = Booking::query()->with(['traveler', 'tour.translations', 'tour.partnerRecord.user'])->find($intent->booking_id);
        $messageRecipient = $intent->purpose === Intent::MESSAGE ? $this->messageRecipient($intent, $booking) : null;
        $email = $intent->purpose === Intent::MESSAGE ? $messageRecipient?->email : $this->authorizedEmail($intent, $booking);
        if ($booking === null || $email === null) {
            $this->complete($intent, 'recipient_unavailable');

            return;
        }
        if ($booking->tour === null) {
            $this->defer($intent, 'booking_tour_unavailable');

            return;
        }

        $mail = match ([$intent->purpose, $intent->recipient_kind]) {
            [Intent::CONFIRMATION, Intent::TRAVELER] => new BookingConfirmedMail($booking),
            [Intent::CONFIRMATION, Intent::SUPPLIER] => new PartnerNewBookingMail($booking),
            [Intent::CANCELLATION, Intent::TRAVELER] => new BookingCancelledMail($booking),
            [Intent::CANCELLATION, Intent::SUPPLIER] => new PartnerBookingCancelledMail($booking),
            [Intent::MESSAGE, Intent::TRAVELER], [Intent::MESSAGE, Intent::SUPPLIER] => new BookingMessageReceivedMail(
                $booking->reference, $intent->recipient_kind, $messageRecipient->locale ?? 'en',
            ),
            default => null,
        };
        if ($mail === null) {
            $this->complete($intent, 'notification_type_unrecognized');

            return;
        }

        try {
            // The intent worker owns delivery and acknowledgement even for legacy queueable mailables.
            Mail::to($email)->sendNow($mail);
        } catch (Throwable) {
            $this->defer($intent, 'mail_delivery_uncertain', true);
            throw new RuntimeException('Booking notification delivery is uncertain.');
        }

        $this->complete($intent);
    }

    private function messageRecipient(Intent $intent, ?Booking $booking): ?User
    {
        $kind = $intent->recipient_kind;
        if (! $booking || ! in_array($kind, [Intent::TRAVELER, Intent::SUPPLIER], true)
            || ! in_array($booking->status, BookingMessageAccess::HISTORY_STATES, true)
            || ($kind === Intent::SUPPLIER && (int) $booking->accepted_partner_id !== $intent->partner_id)) {
            return null;
        }

        $user = BookingMessageAccess::recipient($booking, $kind);
        if (! $user || $user->id !== $intent->recipient_user_id) {
            return null;
        }

        $ownedMessage = BookingConversation::query()->where('booking_id', $booking->id)
            ->where('traveler_user_id', $booking->traveler_id)
            ->where($kind . '_user_id', $user->id)
            ->whereHas('messages', fn (Builder $query) => $query->whereKey($intent->subject_id)->where('sender_type', '!=', $kind))
            ->exists();

        return $ownedMessage ? $user : null;
    }

    private function authorizedEmail(Intent $intent, ?Booking $booking): ?string
    {
        if (! $booking || $booking->anonymized_at !== null
            || ($intent->purpose === Intent::CONFIRMATION && ! $this->confirmationEligible($booking))
            || ($intent->purpose === Intent::CANCELLATION && $booking->status !== Booking::STATUS_CANCELLED)) {
            return null;
        }

        if ($intent->recipient_kind === Intent::TRAVELER && $booking->traveler_id === $intent->recipient_user_id) {
            return $booking->traveler?->email ?: null;
        }

        $partner = $booking->tour?->partnerRecord;
        if ($intent->recipient_kind === Intent::SUPPLIER && $partner?->id === $intent->partner_id
            && $partner?->user_id === $intent->recipient_user_id && $partner?->isPubliclyEligible()) {
            return $partner->user?->email ?: null;
        }

        return null;
    }

    private function sendAdministratorAlert(Intent $intent): void
    {
        if (! config('services.slack.admin_webhook_url')) {
            $this->defer($intent, 'admin_transport_unconfigured');

            return;
        }

        $context = ['reason' => $intent->alert_reason, 'subject_type' => $intent->subject_type, 'subject_id' => $intent->subject_id];
        $message = sprintf('Bookly requires administrator review. Category `%s`, local record `%s:%d`.',
            $intent->alert_reason, $intent->subject_type, $intent->subject_id);

        if ((new SendAdminSlackAlertJob($message, $context))->deliver()) {
            $this->complete($intent);
        } else {
            $this->defer($intent, 'admin_delivery_uncertain', true);
        }
    }

    private function defer(Intent $intent, string $reason, bool $uncertain = false): void
    {
        $updated = $this->ownedClaim($intent)->update([
            'last_error' => $reason,
            'lease_token' => null,
            'lease_expires_at' => null,
            'ambiguous_at' => $intent->ambiguous_at ?? ($uncertain ? now() : null),
            'next_attempt_at' => now()->addSeconds($intent->attempts >= 3 ? 900 : 60),
        ]);

        if ($updated && $intent->attempts >= 3 && $intent->purpose !== Intent::ADMINISTRATOR_ALERT) {
            $this->recordAdministratorAlert('booking_notification_delivery_failed', 'notification', $intent->id);
        }
    }

    private function complete(Intent $intent, ?string $skipReason = null): void
    {
        DB::transaction(function () use ($intent, $skipReason): void {
            $booking = $intent->purpose === Intent::CONFIRMATION
                ? Booking::query()->lockForUpdate()->find($intent->booking_id)
                : null;

            $updated = $this->ownedClaim($intent)->update([
                'sent_at' => $skipReason === null ? now() : null,
                'skipped_at' => $skipReason !== null ? now() : null,
                'last_error' => $skipReason,
                'lease_token' => null,
                'lease_expires_at' => null,
            ]);

            if (! $updated || ! $booking || $booking->confirmation_email_sent_at !== null) {
                return;
            }

            $confirmations = Intent::query()->where('booking_id', $booking->id)->where('purpose', Intent::CONFIRMATION);
            if (! (clone $confirmations)->whereNull('sent_at')->whereNull('skipped_at')->exists()
                && (clone $confirmations)->where('recipient_kind', Intent::TRAVELER)->whereNotNull('sent_at')->exists()) {
                $booking->update(['confirmation_email_sent_at' => now()]);
            }
        });
    }

    /** @return Builder<Intent> */
    private function ownedClaim(Intent $intent): Builder
    {
        return Intent::query()->whereKey($intent->id)->where('lease_token', $intent->lease_token);
    }

    private function dispatchAfterCommit(ShouldQueue $job): void
    {
        DB::afterCommit(function () use ($job): void {
            try {
                Bus::dispatch($job);
            } catch (Throwable) {
                // A lost enqueue leaves the persisted intent due for recovery.
                Log::warning('Booking notification dispatch deferred for recovery', ['job' => $job::class]);
            }
        });
    }
}
