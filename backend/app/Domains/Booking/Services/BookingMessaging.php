<?php

namespace App\Domains\Booking\Services;

use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingMessage;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Domains\Booking\Support\BookingMessageAccess as Access;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class BookingMessaging
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly BookingNotificationIntents $notifications,
        private readonly GovernanceAuditService $audit,
    ) {}

    public function unreadCount(string $actor, int $userId, ?int $partnerId): int
    {
        return Access::conversations($actor, $userId, $partnerId)
            ->join('booking_messages', 'booking_messages.booking_conversation_id', '=', 'booking_conversations.id')
            ->where('booking_messages.sender_type', $this->counterparty($actor))
            ->whereColumn('booking_messages.id', '>', 'booking_conversations.' . $actor . '_read_id')
            ->count();
    }

    public function inbox(string $actor, int $userId, ?int $partnerId, string $search, ?int $before): array
    {
        $owned = Access::conversations($actor, $userId, $partnerId);
        if ($before !== null) {
            abort_unless(BookingMessage::query()->whereKey($before)
                ->whereIn('booking_conversation_id', (clone $owned)->select('booking_conversations.id'))->exists(), 404);
        }

        $query = (clone $owned)->with('booking.tour.translations')->withCount([
            'messages as unread_count' => fn (Builder $query) => $query->where('sender_type', '!=', $actor)
                ->whereColumn('booking_messages.id', '>', 'booking_conversations.' . $actor . '_read_id'),
        ]);
        if ($search !== '') {
            $term = '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->whereHas('booking', fn (Builder $booking) => $booking->where(fn (Builder $scope) => $scope
                ->whereRaw("lower(bookings.reference) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(bookings.tour_option_title) LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('tour', fn (Builder $tour) => $tour
                    ->whereColumn('tours.partner_id', 'bookings.accepted_partner_id')
                    ->whereHas('translations', fn (Builder $translation) => $translation->whereRaw("lower(title) LIKE ? ESCAPE '!'", [$term])))));
        }
        if ($before !== null) {
            $query->where('last_message_id', '<', $before);
        }

        $rows = $query->latest('last_message_id')->limit(self::PAGE_SIZE + 1)->get();
        $page = $rows->take(self::PAGE_SIZE);
        $data = $page->map(fn (BookingConversation $conversation): array => [
            'booking_reference' => $conversation->booking->reference,
            'title' => $this->threadTitle($conversation->booking),
            'last_message_at' => $conversation->last_message_at?->utc()->toIso8601String(),
            'unread_count' => (int) $conversation->getAttribute('unread_count'),
        ])->values()->all();

        return [
            'data' => $data,
            'next_before' => $rows->count() > self::PAGE_SIZE ? $page->last()?->last_message_id : null,
            'unread_count' => $this->unreadCount($actor, $userId, $partnerId),
        ];
    }

    public function history(User $user, string $actor, ?int $partnerId, string $reference, ?int $before): array
    {
        $booking = $this->owned($actor, $user->id, $partnerId, $reference);
        $conversation = $this->conversation($booking, $actor, $user->id, $partnerId);
        $query = $conversation?->messages()->with('sender:id,name');

        if ($before !== null) {
            abort_unless($query && (clone $query)->whereKey($before)->exists(), 404);
            $query->where('id', '<', $before);
        }

        $rows = $query?->latest('id')->limit(self::PAGE_SIZE + 1)->get() ?? collect();
        $page = $rows->take(self::PAGE_SIZE);

        return [
            'messages' => $page->map(fn (BookingMessage $message): array => $this->message($message, $user->id))->values()->all(),
            'next_before' => $rows->count() > self::PAGE_SIZE ? $page->last()?->id : null,
            'can_send' => Access::allows($user, Access::SEND) && $this->maySend($booking, $conversation, $actor),
            'can_mark_read' => $conversation !== null && Access::allows($user, Access::MARK_READ),
            'can_report' => $conversation !== null && Access::allows($user, Access::REPORT),
            'read_through_id' => (int) ($conversation?->getAttribute($actor . '_read_id') ?? 0),
            'unread_count' => $this->threadUnread($conversation, $actor),
        ];
    }

    public function send(User $user, string $actor, ?int $partnerId, string $reference, string $key, string $body): array
    {
        try {
            return DB::transaction(function () use ($user, $actor, $partnerId, $reference, $key, $body): array {
                $booking = $this->owned($actor, $user->id, $partnerId, $reference, lock: true);
                $conversation = $this->conversation($booking, $actor, $user->id, $partnerId);
                if (in_array($booking->status, Access::HISTORY_STATES, true) && ! in_array($booking->status, Access::OPEN_STATES, true)) {
                    abort_unless(Access::allows($user, Access::READ), 403);
                }
                $prior = $conversation?->messages()
                    ->where('sender_type', $actor)->where('client_request_id', $key)->first();
                if ($prior) {
                    abort_unless($prior->sender_user_id === $user->id, 404);
                    abort_unless($prior->body === $body, 409, 'This request identifier was already used.');

                    return ['data' => $this->message($prior, $user->id), 'created' => false];
                }

                abort_unless($this->maySend($booking, $conversation, $actor), 409, 'Messaging is read-only for this booking.');
                $kind = $this->counterparty($actor);
                $recipient = Access::recipient($booking, $kind);
                abort_unless($recipient !== null && $recipient->id !== $user->id, 409, 'Messaging is unavailable for this booking.');
                $conversation ??= BookingConversation::create([
                    'booking_id' => $booking->id,
                    'traveler_user_id' => $actor === Access::TRAVELER ? $user->id : $recipient->id,
                    'supplier_user_id' => $actor === Access::SUPPLIER ? Access::supplierParticipantUserId($user->id, $partnerId) : $recipient->id,
                ]);

                $message = $conversation->messages()->create([
                    'sender_type' => $actor,
                    'sender_user_id' => $user->id,
                    'client_request_id' => $key,
                    'body' => $body,
                ]);
                $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => $message->created_at])->save();
                $this->notifications->recordMessage($message, $booking, $recipient, $kind);

                $message->setRelation('sender', $user);

                return ['data' => $this->message($message, $user->id), 'created' => true];
            });
        } catch (QueryException) {
            // The database exception may include bound private message text.
            abort(503, 'The message could not be saved. Please try again.');
        }
    }

    public function markRead(User $user, string $actor, ?int $partnerId, string $reference, int $messageId): int
    {
        return DB::transaction(function () use ($user, $actor, $partnerId, $reference, $messageId): int {
            $booking = $this->owned($actor, $user->id, $partnerId, $reference, lock: true);
            $conversation = $this->conversation($booking, $actor, $user->id, $partnerId);
            abort_unless($conversation?->messages()->where('sender_type', '!=', $actor)->whereKey($messageId)->exists(), 404);
            $column = $actor . '_read_id';
            if ($messageId > (int) $conversation->getAttribute($column)) {
                $conversation->forceFill([$column => $messageId])->save();
            }

            return $this->threadUnread($conversation, $actor);
        });
    }

    public function report(User $user, string $actor, ?int $partnerId, string $reference, int $messageId, string $reason): array
    {
        return DB::transaction(function () use ($user, $actor, $partnerId, $reference, $messageId, $reason): array {
            $booking = $this->owned($actor, $user->id, $partnerId, $reference, lock: true);
            $conversation = $this->conversation($booking, $actor, $user->id, $partnerId);
            abort_unless($conversation?->messages()->where('sender_type', '!=', $actor)->whereKey($messageId)->exists(), 404);
            $report = BookingMessageReport::firstOrCreate(['message_id' => $messageId, 'reporter_type' => $actor], [
                'reporter_user_id' => $user->id,
                'reason' => $reason,
            ]);
            abort_unless($report->reason === $reason, 409, 'This message already has a report.');
            if ($report->wasRecentlyCreated) {
                $audit = $this->audit->log($user, 'booking_message_report.create', $report, after: ['status' => 'open'], metadata: ['actor_kind' => $actor]);
                abort_unless($audit->exists, 503, 'The report could not be recorded.');
            }

            return ['data' => ['id' => $report->id, 'reason' => $report->reason], 'created' => $report->wasRecentlyCreated];
        });
    }

    private function owned(string $actor, int $userId, ?int $partnerId, string $reference, bool $lock = false): Booking
    {
        $query = Access::bookings($actor, $userId, $partnerId)->where('bookings.reference', $reference);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function conversation(Booking $booking, string $actor, int $userId, ?int $partnerId = null): ?BookingConversation
    {
        $expectedUserId = $actor === Access::SUPPLIER ? Access::supplierParticipantUserId($userId, $partnerId) : $userId;

        $conversation = BookingConversation::query()->where('booking_id', $booking->id)->first();
        if ($conversation !== null) {
            abort_unless((int) $conversation->getAttribute($actor . '_user_id') === $expectedUserId
                && $conversation->traveler_user_id === (int) $booking->traveler_id
                && in_array($booking->status, Access::HISTORY_STATES, true), 404);
        }

        return $conversation;
    }

    private function threadTitle(Booking $booking): ?string
    {
        if ($booking->tour_option_title !== null) {
            return $booking->tour_option_title;
        }

        return $booking->tour && (int) $booking->tour->partner_id === (int) $booking->accepted_partner_id
            ? $booking->supplierTourTitle() : null;
    }

    private function maySend(Booking $booking, ?BookingConversation $conversation, string $actor): bool
    {
        if (! in_array($booking->status, Access::OPEN_STATES, true)) {
            return false;
        }

        $kind = $this->counterparty($actor);
        $recipient = Access::recipient($booking, $kind);

        return $recipient !== null && ($conversation === null || (int) $conversation->getAttribute($kind . '_user_id') === $recipient->id);
    }

    private function counterparty(string $actor): string
    {
        return $actor === Access::TRAVELER ? Access::SUPPLIER : Access::TRAVELER;
    }

    private function threadUnread(?BookingConversation $conversation, string $actor): int
    {
        return $conversation?->messages()->where('sender_type', '!=', $actor)
            ->where('id', '>', (int) $conversation->getAttribute($actor . '_read_id'))->count() ?? 0;
    }

    private function message(BookingMessage $message, int $userId): array
    {
        return [
            'id' => $message->id,
            'body' => $message->body,
            'sender_type' => $message->sender_type,
            'sender_name' => $message->sender?->name,
            'is_mine' => $message->sender_user_id === $userId,
            'created_at' => $message->created_at?->utc()->toIso8601String(),
        ];
    }
}
